<?php

namespace Modules\Channels\Services;

use App\Attachment;
use App\Conversation;
use App\Thread;
use App\User;

/**
 * Данные для раздела «Мессенджеры»: список чатов и сообщения в виде, удобном
 * для ленты мессенджера, а не для почтового окна.
 *
 * Права те же, что у ядра: сотрудник видит чат, только если видит его ящик.
 */
class Messenger
{
    /** Сколько чатов держать в списке. Старые остаются доступны поиском ядра. */
    const LIST_LIMIT = 200;

    /** Отметка в сессии: этот чат человек сейчас смотрит в почтовом окне (карточке). */
    const CARD_SESSION = 'channels_card_';

    /** Подписи, которые приём ставит вместо текста у файла без подписи. */
    const NO_CAPTION = ['Файл без подписи', 'Файлы без подписи'];

    /** Ящики подключений (ботов), которые видит сотрудник. */
    public static function mailboxIdsFor(User $user): array
    {
        $channel = ChannelRegistry::channelMailboxIds();
        if (!$channel) {
            return [];
        }
        $visible = $user->mailboxesCanView(true)->pluck('id')->map(function ($id) {
            return (int) $id;
        })->all();

        return array_values(array_intersect($channel, $visible));
    }

    /** Коды установленных каналов — чтобы в ящик бота не затесалось ничего постороннего. */
    private static function codes(): array
    {
        return array_values(array_map(function ($class) {
            return (int) $class::code();
        }, ChannelRegistry::classes()));
    }

    /** Чаты из мессенджеров, которые видит сотрудник, — свежие сверху. */
    public static function chats(User $user)
    {
        $mailboxIds = self::mailboxIdsFor($user);
        $codes = self::codes();
        if (!$mailboxIds || !$codes) {
            return collect();
        }

        return Conversation::whereIn('mailbox_id', $mailboxIds)
            ->whereIn('channel', $codes)
            ->where('state', Conversation::STATE_PUBLISHED)
            ->with('customer')
            ->orderByRaw('COALESCE(last_reply_at, created_at) DESC')
            ->orderBy('id', 'desc')
            ->limit(self::LIST_LIMIT)
            ->get();
    }

    /**
     * Боты и мессенджеры для левой колонки: только те, чьи ящики сотрудник видит.
     *
     * @param \Illuminate\Support\Collection|null $chats чтобы посчитать «ждут ответа»
     */
    public static function accountsFor(User $user, $chats = null): array
    {
        $visible = self::mailboxIdsFor($user);
        $waiting = [];
        foreach ($chats ?: [] as $c) {
            if (self::isWaiting($c)) {
                $waiting[(int) $c->mailbox_id] = ($waiting[(int) $c->mailbox_id] ?? 0) + 1;
            }
        }

        $out = [];
        foreach (ChannelRegistry::accounts() as $a) {
            if (!in_array((int) $a->mailbox_id, $visible, true)) {
                continue;
            }
            $class = ChannelRegistry::classes()[$a->driver] ?? null;
            $out[] = [
                'id'      => (int) $a->id,
                'driver'  => (string) $a->driver,
                'channel' => $class ? $class::title() : $a->driver,
                'name'    => (string) $a->name,
                'active'  => (bool) $a->active,
                'waiting' => $waiting[(int) $a->mailbox_id] ?? 0,
                // Умеет писать первым (личный аккаунт) — для кнопки «Написать».
                'start'   => $class && in_array(\Modules\Channels\Contracts\StartsChats::class, class_implements($class) ?: [], true),
            ];
        }

        return $out;
    }

    /** Ждёт ли чат ответа: последним написал клиент, а диалог не закрыт. */
    public static function isWaiting(Conversation $c): bool
    {
        return (int) $c->status === Conversation::STATUS_ACTIVE
            && (int) $c->last_reply_from === Conversation::PERSON_CUSTOMER;
    }

    /** Для значка в меню — на каждой странице, поэтому одним подсчётом в базе. */
    public static function waitingCount(User $user): int
    {
        $mailboxIds = self::mailboxIdsFor($user);
        $codes = self::codes();
        if (!$mailboxIds || !$codes) {
            return 0;
        }

        return (int) Conversation::whereIn('mailbox_id', $mailboxIds)
            ->whereIn('channel', $codes)
            ->where('state', Conversation::STATE_PUBLISHED)
            ->where('status', Conversation::STATUS_ACTIVE)
            ->where('last_reply_from', Conversation::PERSON_CUSTOMER)
            ->count();
    }

    /**
     * @param array $last последние сообщения чатов, см. lastMessages(); без него —
     *                    запрос на один этот чат
     */
    public static function chatData(Conversation $c, ?array $last = null): array
    {
        $driver = ChannelRegistry::byCode((int) $c->channel);
        $name = $c->customer ? trim((string) $c->customer->getFullName(true)) : '';
        $at = $c->last_reply_at ?: $c->created_at;
        if ($last === null) {
            $last = self::lastMessages([(int) $c->id]);
        }
        $lastThread = $last[(int) $c->id] ?? null;
        $account = ChannelRegistry::accountForMailbox((int) $c->mailbox_id);

        return [
            'id'      => (int) $c->id,
            'account' => $account ? (int) $account->id : null,
            'bot'     => $account ? (string) $account->name : '',
            'name'    => $name !== '' ? $name : 'Клиент',
            'channel' => $driver ? $driver::title() : 'Мессенджер',
            'preview' => self::previewOf($lastThread),
            'mine'    => $lastThread && (int) $lastThread->type === Thread::TYPE_MESSAGE,
            'time'    => $at ? $at->toIso8601String() : null,
            'waiting' => self::isWaiting($c),
            'closed'  => (int) $c->status === Conversation::STATUS_CLOSED,
            'card'    => self::cardUrl($c),
        ];
    }

    /** Почтовое окно диалога — через раздел, который запомнит выбор (см. MessengerController::card). */
    private static function cardUrl(Conversation $c): string
    {
        return route('channels.messenger.card', ['id' => $c->id]);
    }

    /**
     * Последнее сообщение каждого чата — одним запросом на весь список.
     * Своё поле preview ядро для чатов не заполняет, поэтому берём из самих сообщений.
     *
     * @return array [id диалога => Thread]
     */
    public static function lastMessages(array $conversationIds): array
    {
        if (!$conversationIds) {
            return [];
        }
        $ids = Thread::whereIn('conversation_id', $conversationIds)
            ->whereIn('type', [Thread::TYPE_CUSTOMER, Thread::TYPE_MESSAGE])
            ->where('state', Thread::STATE_PUBLISHED)
            ->groupBy('conversation_id')
            ->selectRaw('MAX(id) as id')
            ->pluck('id')
            ->all();
        if (!$ids) {
            return [];
        }

        return Thread::whereIn('id', $ids)
            ->get(['id', 'conversation_id', 'type', 'body', 'has_attachments'])
            ->keyBy('conversation_id')
            ->all();
    }

    /** Строка под именем в списке. */
    private static function previewOf($thread): string
    {
        if (!$thread) {
            return '';
        }
        $html = preg_replace('~<(br|/p|/div)[^>]*>~i', ' ', (string) $thread->body) ?? '';
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/[\s\x{00A0}\x{200B}]+/u', ' ', $text) ?? '');
        if ($text === '' || in_array($text, self::NO_CAPTION, true)) {
            return $thread->has_attachments ? 'Файл' : '';
        }

        return mb_substr($text, 0, 90);
    }

    /**
     * Сообщения чата для ленты.
     *
     * @param int|null $afterId только новее этого сообщения
     * @param string|null $changedSince и те, что изменились с этого времени: файл
     *                    к сообщению клиента сохраняется уже после самого сообщения, и
     *                    без этого опрос мог показать сообщение без картинки навсегда
     */
    public static function messages(Conversation $c, ?int $afterId = null, ?string $changedSince = null): array
    {
        $q = Thread::where('conversation_id', $c->id)
            ->whereIn('type', [Thread::TYPE_CUSTOMER, Thread::TYPE_MESSAGE, Thread::TYPE_NOTE])
            ->where('state', Thread::STATE_PUBLISHED);
        if ($afterId !== null) {
            $q->where(function ($q) use ($afterId, $changedSince) {
                $q->where('id', '>', $afterId);
                if ($changedSince) {
                    $q->orWhere('updated_at', '>=', $changedSince);
                }
            });
        }
        $threads = $q->orderBy('created_at')->orderBy('id')->get();
        if ($threads->isEmpty()) {
            return [];
        }

        $files = Attachment::whereIn('thread_id', $threads->pluck('id')->all())
            ->orderBy('id')->get()->groupBy('thread_id');
        $users = User::whereIn('id', $threads->pluck('created_by_user_id')->filter()->unique()->all())
            ->get()->keyBy('id');

        $out = [];
        foreach ($threads as $t) {
            $out[] = self::messageData($t, $files->get($t->id, collect()), $users);
        }

        return $out;
    }

    private static function messageData(Thread $t, $attachments, $users): array
    {
        $type = (int) $t->type;
        $dir = $type === Thread::TYPE_CUSTOMER ? 'in' : ($type === Thread::TYPE_NOTE ? 'note' : 'out');

        $author = '';
        if ($dir !== 'in' && $t->created_by_user_id && $users->has($t->created_by_user_id)) {
            $author = (string) $users->get($t->created_by_user_id)->getFullName();
        }

        $files = [];
        foreach ($attachments as $a) {
            try {
                $files[] = [
                    'name'  => (string) $a->file_name,
                    'url'   => $a->url(),
                    'image' => strpos((string) $a->mime_type, 'image/') === 0,
                    'size'  => $a->size ? Attachment::formatBytes($a->size) : '',
                ];
            } catch (\Throwable $e) {
                \Log::error('[channels] вложение в ленте: '.$e->getMessage());
            }
        }

        $html = self::bodyHtml($t, (bool) $files);
        $time = $t->created_at;

        return [
            'id'     => (int) $t->id,
            'dir'    => $dir,
            'author' => $author,
            'html'   => $html,
            'files'  => $files,
            'time'   => $time ? $time->toIso8601String() : null,
            // Отпечаток содержимого: лента перерисует сообщение, только если он сменился.
            'v'      => md5($html.'|'.count($files)),
        ];
    }

    /**
     * Текст сообщения для пузыря.
     *
     * Очистку делает ядро (getCleanBody) — та же, что в почтовом окне. Убираем то, что
     * в мессенджере лишнее: картинки-вложения в тексте (они показываются миниатюрой
     * из списка файлов), подпись «Файл без подписи» и невидимый символ ответа одним файлом.
     */
    private static function bodyHtml(Thread $t, bool $hasFiles): string
    {
        try {
            $html = (string) $t->getCleanBody();
        } catch (\Throwable $e) {
            $html = e(strip_tags((string) $t->body));
        }
        $html = preg_replace('~<p>\s*<img[^>]+/storage/attachment/[^>]*>\s*</p>~i', '', $html) ?? $html;
        $html = preg_replace('~<img[^>]+/storage/attachment/[^>]*>~i', '', $html) ?? $html;
        $html = str_replace(["\u{200B}", "\u{FEFF}"], '', $html);

        $plain = trim(preg_replace('/[\s\x{00A0}]+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if ($plain === '' || ($hasFiles && in_array($plain, self::NO_CAPTION, true))) {
            return '';
        }

        return trim($html);
    }
}
