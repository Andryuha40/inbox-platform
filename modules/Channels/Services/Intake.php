<?php

namespace Modules\Channels\Services;

use App\Attachment;
use App\Conversation;
use App\Customer;
use App\Thread;
use Illuminate\Support\Facades\DB;

/**
 * Приём сообщения из канала в переписку.
 *
 * Одна точка на все каналы: драйвер приносит разобранное сообщение, дальше всё
 * одинаково — отсеять повтор, найти или завести клиента, продолжить открытый диалог
 * или начать новый, сохранить вложения.
 *
 * Диалог создаётся типа «чат»: ядро для таких диалогов не шлёт письма, а поднимает
 * действие chat_conversation.send_reply — его слушает драйвер, чтобы ответ ушёл
 * обратно в мессенджер (см. Outgoing).
 */
class Intake
{
    /** Сколько часов продолжаем прежний диалог, а не заводим новый. */
    const CONTINUE_HOURS = 72;

    /** Вложение крупнее просто не берём: память контейнера не резиновая. */
    const MAX_ATTACHMENT_BYTES = 25000000;

    /**
     * @param array $message [
     *     'external_id'         => кто написал, в терминах канала (обязательно),
     *     'text'                => текст сообщения (обязателен, если нет вложений),
     *     'name'                => как показывать клиента,
     *     'subject'             => тема нового диалога,
     *     'created_at'          => время сообщения,
     *     'external_message_id' => идентификатор сообщения в канале — защита от повторов,
     *     'attachments'         => [['name' => ..., 'mime' => ..., 'content' => сырые байты]],
     *     'direction'           => 'out' — сообщение не от клиента, а клиенту: написано
     *                              с телефона владельцем личного аккаунта; ложится
     *                              в переписку ответом сотрудника 'user_id',
     * ]
     *
     * @return Conversation|null диалог, в который легло сообщение; null — повтор или отказ
     */
    public static function message(int $channelCode, int $mailboxId, array $message): ?Conversation
    {
        $externalId = trim((string) ($message['external_id'] ?? ''));
        $text = trim((string) ($message['text'] ?? ''));
        $attachments = self::saneAttachments($message['attachments'] ?? []);
        if ($externalId === '' || ($text === '' && !$attachments)) {
            \Log::error('[channels] сообщение без отправителя или пустое — пропущено');

            return null;
        }

        // Повтор того же сообщения: мессенджер не получил наш ответ и прислал заново.
        // Отметку ставим ДО приёма, а не после: скачивание файла может идти дольше,
        // чем мессенджер ждёт ответа, и повтор приходит, пока первый запрос ещё в работе.
        // Проверка «есть ли отметка» с записью в конце пропустила бы оба. Уникальный
        // индекс пускает только первого — второй получает отказ на вставке.
        $messageId = trim((string) ($message['external_message_id'] ?? ''));
        $claim = null;
        if ($messageId !== '') {
            $claim = self::claim($channelCode, $messageId);
            if ($claim === false) {
                return null;
            }
        }

        // Любой сбой после отметки снимает её: иначе повтор от мессенджера, который
        // мог бы доставить сообщение со второй попытки, считался бы дублем навсегда.
        try {
            return self::accept($channelCode, $mailboxId, $message, $externalId, $text, $attachments, $claim);
        } catch (\Throwable $e) {
            self::release($claim);
            throw $e;
        }
    }

    private static function accept(int $channelCode, int $mailboxId, array $message, string $externalId,
                                   string $text, array $attachments, $claim): ?Conversation
    {
        $customer = self::customer($channelCode, $externalId, (string) ($message['name'] ?? ''));
        if (!$customer) {
            self::release($claim);

            return null;
        }

        // Вложение без подписи — сообщение не пустое: так и пишем, иначе диалог выглядит дырявым.
        $body = $text !== ''
            ? nl2br(e($text))
            : e(count($attachments) === 1 ? 'Файл без подписи' : 'Файлы без подписи');
        $createdAt = $message['created_at'] ?? now();

        if (($message['direction'] ?? 'in') === 'out') {
            // Ответ, написанный на телефоне: в переписке он должен быть, иначе сотрудник
            // увидит вопрос клиента без ответа и ответит второй раз. Ложится без событий
            // ядра (никаких уведомлений «клиент написал») и с отметкой «уже отправлено».
            [$conversation, $thread] = self::outgoing($channelCode, $mailboxId, $customer, $body,
                (int) ($message['user_id'] ?? 0), (string) ($message['subject'] ?? ''), $attachments);
            Outgoing::markSent($channelCode, $thread);
            self::bind($claim, $conversation, $thread);
            self::remember($mailboxId, $customer, $externalId, $message);

            return $conversation;
        }

        $conversation = self::openConversation($customer->id, $mailboxId, $channelCode);
        $new = !$conversation;
        if (!$new) {
            // Продолжение диалога — тем же путём, каким ядро создаёт и новый диалог
            // (Thread::createExtended). Он сам ставит время ответа, переоткрывает закрытый
            // диалог, двигает его по папкам и поднимает событие «клиент ответил», на котором
            // висят уведомления сотрудникам. Простой Thread::create ничего этого не делает:
            // первое сообщение приходило со звуком, а следующие — молча.
            $thread = Thread::createExtended([
                'type'        => Thread::TYPE_CUSTOMER,
                'body'        => $body,
                'customer_id' => $customer->id,
            ], $conversation, $customer);
            if (!$thread) {
                \Log::error('[channels] не удалось добавить сообщение в диалог '.$conversation->id);
                self::release($claim);

                return null;
            }
            $conversation = $conversation->fresh();
        } else {
            $subject = trim((string) ($message['subject'] ?? '')) !== ''
                ? (string) $message['subject']
                : ($text !== '' ? mb_substr($text, 0, 60) : 'Сообщение из канала');

            $result = Conversation::create([
                'type'        => Conversation::TYPE_CHAT,
                'subject'     => $subject,
                'mailbox_id'  => $mailboxId,
                'source_type' => Conversation::SOURCE_TYPE_WEB,
                'channel'     => $channelCode,
                'state'       => Conversation::STATE_PUBLISHED,
            ], [[
                'type'        => Thread::TYPE_CUSTOMER,
                'body'        => $body,
                'customer_id' => $customer->id,
                'source_via'  => Thread::PERSON_CUSTOMER,
                'source_type' => Thread::SOURCE_TYPE_WEB,
                'created_at'  => $createdAt,
            ]], $customer);

            if (!is_array($result) || empty($result['conversation']) || empty($result['thread'])) {
                \Log::error('[channels] не удалось создать диалог для канала '.$channelCode);
                self::release($claim);

                return null;
            }
            $conversation = $result['conversation'];
            $thread = $result['thread'];
        }

        if ($attachments) {
            self::saveAttachments($attachments, $conversation, $thread);
        }
        self::bind($claim, $conversation, $thread);
        self::remember($mailboxId, $customer, $externalId, $message);

        // Модулям (рассылки и т. п.): сообщение принято. Сбой подписчика не должен
        // стоить клиенту его сообщения — оно уже в переписке.
        try {
            \Eventy::action('channels.message_received', $conversation, $message,
                ChannelRegistry::accountForMailbox($mailboxId));
        } catch (\Throwable $e) {
            \Log::error('[channels] обработчик входящего сообщения: '.$e->getMessage());
        }

        // Событий здесь не поднимаем: ядро делает это само. Уведомления сотрудникам
        // и действия модулей идут из Thread::createExtended (и для нового диалога, и для
        // продолжения), а обновление открытых страниц — из наблюдателя ThreadObserver
        // на каждое сообщение клиента. Своя рассылка поверх дала бы двойные уведомления.

        return $conversation;
    }

    /** Клиент канала по его идентификатору — для «написать первым». */
    public static function customerFor(int $channelCode, string $externalId, string $name): ?Customer
    {
        return self::customer($channelCode, $externalId, $name);
    }

    /** Запомнить собеседника подключения — для «написать первым» и рассылок. */
    public static function rememberContact(int $mailboxId, Customer $customer, string $externalId, array $message): void
    {
        self::remember($mailboxId, $customer, $externalId, $message);
    }

    /**
     * Запомнить, что человек писал этому боту: теперь бот может писать ему первым
     * (рассылки, «написать первым»). Заодно снимаем отметку «заблокировал бота» —
     * раз пишет, значит разблокировал.
     */
    private static function remember(int $mailboxId, Customer $customer, string $externalId, array $message): void
    {
        try {
            $account = ChannelRegistry::accountForMailbox($mailboxId);
            if (!$account) {
                return;
            }
            $username = ltrim(trim((string) ($message['username'] ?? '')), '@');
            $values = [
                'external_id'     => mb_substr($externalId, 0, 191),
                'name'            => mb_substr(trim((string) ($message['name'] ?? '')), 0, 191) ?: null,
                'last_message_at' => now(),
                'blocked_at'      => null,
                'updated_at'      => now(),
            ];
            if ($username !== '') {
                $values['username'] = mb_strtolower(mb_substr($username, 0, 191));
            }
            $key = ['account_id' => $account->id, 'customer_id' => $customer->id];
            if (DB::table('channel_contacts')->where($key)->exists()) {
                DB::table('channel_contacts')->where($key)->update($values);
            } else {
                DB::table('channel_contacts')->insert($key + $values + ['created_at' => now()]);
            }
        } catch (\Throwable $e) {
            // Таблицы ещё нет или сбой базы — сообщение важнее справочника.
            \Log::error('[channels] справочник контактов: '.$e->getMessage());
        }
    }

    /**
     * Написать человеку первым — рассылка или «написать первым».
     *
     * Сообщение ложится в его чат с этим ботом (продолжает свежий или открывает новый),
     * чтобы ответ клиента пришёл в переписку с контекстом. Создаётся без событий ядра:
     * при рассылке на сотни человек события дали бы сотни уведомлений сотрудникам.
     * Отправку делает Outgoing::deliver() — с той же защитой от двойной отправки.
     *
     * @return array [Conversation, Thread]
     */
    public static function outgoing(int $channelCode, int $mailboxId, Customer $customer, string $html, int $userId,
                                    string $subject = '', array $attachments = []): array
    {
        $conversation = self::openConversation($customer->id, $mailboxId, $channelCode);
        if (!$conversation) {
            $conversation = new Conversation();
            $conversation->type = Conversation::TYPE_CHAT;
            $conversation->subject = $subject !== '' ? $subject : ('Сообщение: '.trim((string) $customer->getFullName(true)));
            $conversation->mailbox_id = $mailboxId;
            $conversation->source_via = Conversation::PERSON_USER;
            $conversation->source_type = Conversation::SOURCE_TYPE_WEB;
            $conversation->customer_id = $customer->id;
            $conversation->customer_email = '';
            $conversation->state = Conversation::STATE_PUBLISHED;
            $conversation->status = Conversation::STATUS_PENDING;
            $conversation->channel = $channelCode;
            $conversation->created_by_user_id = $userId;
            $conversation->preview = '';
            $conversation->updateFolder();
            $conversation->save();
        }

        // Счётчики, время ответа и начало сообщения в списке ставит наблюдатель ядра.
        $thread = Thread::create($conversation, Thread::TYPE_MESSAGE, $html, [
            'created_by_user_id' => $userId,
            'source_via'         => Thread::PERSON_USER,
            'source_type'        => Thread::SOURCE_TYPE_WEB,
            'customer_id'        => $customer->id,
        ]);
        // Картинка рассылки — вложением сообщения: так её отправит драйвер и покажет лента.
        $attachments = self::saneAttachments($attachments);
        if ($attachments) {
            self::saveAttachments($attachments, $conversation, $thread);
        }
        $conversation = $conversation->fresh();
        if ((int) $conversation->status !== Conversation::STATUS_PENDING) {
            // Ждём ответа клиента — чат не должен висеть «ждёт ответа» у сотрудников.
            $conversation->status = Conversation::STATUS_PENDING;
            $conversation->updateFolder();
            $conversation->save();
        }
        $conversation->mailbox->updateFoldersCounters();

        return [$conversation, $thread];
    }

    /** Отсекаем пустые и слишком крупные файлы до того, как они займут память и диск. */
    private static function saneAttachments($attachments): array
    {
        $out = [];
        foreach ((array) $attachments as $a) {
            $content = (string) ($a['content'] ?? '');
            if ($content === '') {
                continue;
            }
            if (strlen($content) > self::MAX_ATTACHMENT_BYTES) {
                \Log::error('[channels] вложение «'.($a['name'] ?? '?').'» больше допустимого — пропущено');
                continue;
            }
            $out[] = [
                'name'    => (string) ($a['name'] ?? 'file'),
                'mime'    => (string) ($a['mime'] ?? 'application/octet-stream'),
                'content' => $content,
            ];
        }

        return $out;
    }

    private static function saveAttachments(array $attachments, Conversation $conversation, Thread $thread): void
    {
        $saved = 0;
        $images = [];
        foreach ($attachments as $a) {
            try {
                $ext = pathinfo($a['name'], PATHINFO_EXTENSION);
                $ok = Attachment::create(
                    $a['name'],
                    $a['mime'],
                    Attachment::detectType($a['mime'], $ext),
                    $a['content'],
                    null,
                    false,
                    $thread->id
                );
                if ($ok) {
                    $saved++;
                    if (is_object($ok) && strpos($a['mime'], 'image/') === 0) {
                        $images[] = $ok;
                    }
                }
            } catch (\Throwable $e) {
                // Потерянное вложение не должно уронить приём самого сообщения.
                \Log::error('[channels] вложение «'.$a['name'].'»: '.$e->getMessage());
            }
        }
        if (!$saved) {
            return;
        }
        // Картинку показываем прямо в переписке. Иначе фото из мессенджера выглядит
        // как безымянный файл, который надо скачать, — в чате это неестественно.
        //
        // Без class и style: при показе ядро вычищает оба атрибута из текста сообщения.
        // Размер миниатюры и разворот по нажатию держатся на положении картинки
        // (внутри .thread-content) и её адресе вложения — см. channels.css.
        if ($images) {
            $html = '';
            foreach ($images as $image) {
                try {
                    $html .= '<p><img src="'.e($image->url()).'" alt=""></p>';
                } catch (\Throwable $e) {
                    \Log::error('[channels] предпросмотр картинки: '.$e->getMessage());
                }
            }
            if ($html !== '') {
                $thread->body = $thread->body.$html;
                $thread->save();
            }
        }
        // Без этих отметок ядро не покажет скрепку ни в диалоге, ни в списке.
        $thread->has_attachments = true;
        $thread->save();
        $conversation->has_attachments = true;
        $conversation->save();
    }

    /**
     * Занять сообщение до приёма.
     *
     * @return int|false|null id отметки; false — сообщение уже принято или принимается
     *                        прямо сейчас; null — таблицы нет, работаем без защиты
     */
    private static function claim(int $channelCode, string $messageId)
    {
        try {
            return (int) DB::table('channel_messages')->insertGetId([
                'channel'     => $channelCode,
                'external_id' => mb_substr($messageId, 0, 191),
                'created_at'  => now(),
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            // 23000 — нарушение уникальности: это повтор, его и отсекаем.
            if ((string) $e->getCode() === '23000') {
                return false;
            }
            // Иная ошибка — скорее всего, миграция ещё не применена. Принимаем без
            // защиты от повторов: лучше редкий дубль, чем потерянное сообщение.
            \Log::error('[channels] отметка сообщения: '.$e->getMessage());

            return null;
        } catch (\Throwable $e) {
            \Log::error('[channels] отметка сообщения: '.$e->getMessage());

            return null;
        }
    }

    /**
     * Снять отметку, если принять не удалось. Иначе повтор от мессенджера, который
     * мог бы доставить сообщение со второй попытки, навсегда считался бы дублем.
     */
    private static function release($claim): void
    {
        if (!$claim) {
            return;
        }
        try {
            DB::table('channel_messages')->where('id', $claim)->delete();
        } catch (\Throwable $e) {
            \Log::error('[channels] снятие отметки: '.$e->getMessage());
        }
    }

    /** Связать отметку с тем, куда сообщение легло: пригодится при разборе. */
    private static function bind($claim, Conversation $conversation, Thread $thread): void
    {
        if (!$claim) {
            return;
        }
        try {
            DB::table('channel_messages')->where('id', $claim)->update([
                'thread_id'       => $thread->id,
                'conversation_id' => $conversation->id,
            ]);
        } catch (\Throwable $e) {
            \Log::error('[channels] привязка отметки: '.$e->getMessage());
        }
    }

    /**
     * Недавний диалог этого клиента в этом канале. Продолжаем его, пока переписка свежая:
     * иначе на каждое «спасибо» заводился бы новый диалог.
     *
     * Закрытый тоже подходит — сотрудник закрыл чат, а клиент дописал: диалог открывается
     * снова, как ядро делает с ответом на письмо. Удалённые и спам не продолжаем.
     */
    private static function openConversation(int $customerId, int $mailboxId, int $channelCode): ?Conversation
    {
        return Conversation::where('customer_id', $customerId)
            ->where('mailbox_id', $mailboxId)
            ->where('channel', $channelCode)
            ->where('state', Conversation::STATE_PUBLISHED)
            ->whereIn('status', [Conversation::STATUS_ACTIVE, Conversation::STATUS_PENDING,
                                 Conversation::STATUS_CLOSED])
            ->where('updated_at', '>=', now()->subHours(self::CONTINUE_HOURS))
            ->orderBy('id', 'desc')
            ->first();
    }

    /**
     * Клиент канала: ищем по связке «канал + идентификатор», при первом сообщении заводим.
     *
     * Ищем в двух местах, и порядок важен. Ядро хранит первый канал клиента прямо в его
     * карточке (customers.channel/channel_id), а отдельную строку в customer_channel
     * заводит только для второго и последующих. Если искать лишь в customer_channel,
     * на каждое сообщение будет создаваться новый клиент и новый диалог.
     */
    private static function customer(int $channelCode, string $externalId, string $name): ?Customer
    {
        try {
            $customer = Customer::where('channel', $channelCode)
                ->where('channel_id', $externalId)
                ->first();
            if ($customer) {
                return $customer;
            }

            $link = DB::table('customer_channel')
                ->where('channel', $channelCode)
                ->where('channel_id', mb_substr($externalId, 0, 64))
                ->first();
            if ($link) {
                $customer = Customer::find($link->customer_id);
                if ($customer) {
                    return $customer;
                }
            }

            $parts = preg_split('/\s+/', trim($name), 2);
            $customer = Customer::createWithoutEmail([
                'first_name' => mb_substr($parts[0] ?? '', 0, 50) ?: 'Клиент',
                'last_name'  => mb_substr($parts[1] ?? '', 0, 50),
                'channel'    => $channelCode,
                'channel_id' => $externalId,
            ]);
            if (!$customer) {
                \Log::error('[channels] не удалось завести клиента для '.$externalId);

                return null;
            }
            $customer->addChannel($channelCode, $externalId);

            return $customer;
        } catch (\Throwable $e) {
            \Log::error('[channels] клиент канала: '.$e->getMessage());

            return null;
        }
    }
}
