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
        $messageId = trim((string) ($message['external_message_id'] ?? ''));
        if ($messageId !== '' && self::seen($channelCode, $messageId)) {
            return null;
        }

        $customer = self::customer($channelCode, $externalId, (string) ($message['name'] ?? ''));
        if (!$customer) {
            return null;
        }

        // Вложение без подписи — сообщение не пустое: так и пишем, иначе диалог выглядит дырявым.
        $body = $text !== ''
            ? nl2br(e($text))
            : e(count($attachments) === 1 ? 'Файл без подписи' : 'Файлы без подписи');
        $createdAt = $message['created_at'] ?? now();

        $conversation = self::openConversation($customer->id, $mailboxId, $channelCode);
        if ($conversation) {
            $thread = Thread::create($conversation, Thread::TYPE_CUSTOMER, $body, [
                'customer_id' => $customer->id,
                'source_via'  => Thread::PERSON_CUSTOMER,
                'source_type' => Thread::SOURCE_TYPE_WEB,
                'created_at'  => $createdAt,
                'user_id'     => null,
            ]);
            $conversation->setPreview($text !== '' ? $text : 'Файл');
            $conversation->last_reply_at = $createdAt;
            $conversation->last_reply_from = Conversation::PERSON_CUSTOMER;
            if ($conversation->status == Conversation::STATUS_CLOSED) {
                $conversation->status = Conversation::STATUS_ACTIVE;
            }
            $conversation->updateFolder();
            $conversation->save();
            $conversation->mailbox->updateFoldersCounters();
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

            if (!is_array($result) || empty($result['conversation'])) {
                \Log::error('[channels] не удалось создать диалог для канала '.$channelCode);

                return null;
            }
            $conversation = $result['conversation'];
            $thread = $result['thread'];
        }

        if ($attachments && $thread) {
            self::saveAttachments($attachments, $conversation, $thread);
        }
        if ($messageId !== '') {
            self::remember($channelCode, $messageId, $conversation, $thread);
        }

        // Сообщить открытым страницам, что пришло новое сообщение. Без этого звук
        // уведомления раздаётся, а список и диалог обновляются только по F5:
        // ядро рассылает эти события само при приёме почты, а нам нужно позвать их руками.
        if ($thread) {
            try {
                Conversation::refreshConversations($conversation, $thread);
            } catch (\Throwable $e) {
                \Log::error('[channels] обновление открытых страниц: '.$e->getMessage());
            }
        }

        return $conversation;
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
        if ($images) {
            $html = '';
            foreach ($images as $image) {
                try {
                    $html .= '<p><img class="ch-photo" src="'.e($image->url()).'" alt=""></p>';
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

    /** Это сообщение уже принимали? */
    private static function seen(int $channelCode, string $messageId): bool
    {
        try {
            return DB::table('channel_messages')
                ->where('channel', $channelCode)
                ->where('external_id', $messageId)
                ->exists();
        } catch (\Throwable $e) {
            // Таблицы может не быть, если миграция ещё не применена: тогда работаем
            // как раньше — без защиты от повторов, но без отказа в приёме.
            \Log::error('[channels] проверка повтора: '.$e->getMessage());

            return false;
        }
    }

    private static function remember(int $channelCode, string $messageId, Conversation $conversation, $thread): void
    {
        try {
            DB::table('channel_messages')->insert([
                'channel'         => $channelCode,
                'external_id'     => mb_substr($messageId, 0, 191),
                'thread_id'       => $thread ? $thread->id : null,
                'conversation_id' => $conversation->id,
                'created_at'      => now(),
            ]);
        } catch (\Throwable $e) {
            \Log::error('[channels] отметка принятого сообщения: '.$e->getMessage());
        }
    }

    /**
     * Открытый диалог этого клиента в этом канале. Продолжаем его, пока переписка свежая:
     * иначе на каждое «спасибо» через неделю заводился бы новый диалог.
     */
    private static function openConversation(int $customerId, int $mailboxId, int $channelCode): ?Conversation
    {
        return Conversation::where('customer_id', $customerId)
            ->where('mailbox_id', $mailboxId)
            ->where('channel', $channelCode)
            ->where('state', Conversation::STATE_PUBLISHED)
            ->whereIn('status', [Conversation::STATUS_ACTIVE, Conversation::STATUS_PENDING])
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
