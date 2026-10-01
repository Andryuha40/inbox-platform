<?php

namespace Modules\Channels\Services;

use App\Conversation;
use App\Customer;
use App\Thread;
use Illuminate\Support\Facades\DB;

/**
 * Приём сообщения из канала в переписку.
 *
 * Одна точка на все каналы: драйвер приносит разобранное сообщение, дальше всё
 * одинаково — найти или завести клиента, продолжить открытый диалог или начать новый.
 *
 * Диалог создаётся типа «чат»: ядро для таких диалогов не шлёт письма, а поднимает
 * действие chat_conversation.send_reply — его и слушает драйвер, чтобы ответ ушёл
 * обратно в мессенджер.
 */
class Intake
{
    /** Сколько часов продолжаем прежний диалог, а не заводим новый. */
    const CONTINUE_HOURS = 72;

    /**
     * @param array $message ['external_id', 'name', 'text', 'subject'?, 'created_at'?]
     *
     * @return Conversation|null диалог, в который легло сообщение
     */
    public static function message(int $channelCode, int $mailboxId, array $message): ?Conversation
    {
        $externalId = trim((string) ($message['external_id'] ?? ''));
        $text = trim((string) ($message['text'] ?? ''));
        if ($externalId === '' || $text === '') {
            \Log::error('[channels] сообщение без отправителя или без текста — пропущено');

            return null;
        }

        $customer = self::customer($channelCode, $externalId, (string) ($message['name'] ?? ''));
        if (!$customer) {
            return null;
        }

        $body = nl2br(e($text));
        $createdAt = $message['created_at'] ?? now();

        $conversation = self::openConversation($customer->id, $mailboxId, $channelCode);
        if ($conversation) {
            Thread::create($conversation, Thread::TYPE_CUSTOMER, $body, [
                'customer_id' => $customer->id,
                'source_via'  => Thread::PERSON_CUSTOMER,
                'source_type' => Thread::SOURCE_TYPE_WEB,
                'created_at'  => $createdAt,
                'user_id'     => null,
            ]);
            $conversation->setPreview($text);
            $conversation->last_reply_at = $createdAt;
            $conversation->last_reply_from = Conversation::PERSON_CUSTOMER;
            if ($conversation->status == Conversation::STATUS_CLOSED) {
                $conversation->status = Conversation::STATUS_ACTIVE;
            }
            $conversation->updateFolder();
            $conversation->save();
            $conversation->mailbox->updateFoldersCounters();

            return $conversation;
        }

        $subject = trim((string) ($message['subject'] ?? '')) !== ''
            ? (string) $message['subject']
            : mb_substr($text, 0, 60);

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

        return $result['conversation'];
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

    /** Клиент канала: ищем по связке «канал + идентификатор», при первом сообщении заводим. */
    private static function customer(int $channelCode, string $externalId, string $name): ?Customer
    {
        try {
            $link = DB::table('customer_channel')
                ->where('channel', $channelCode)
                ->where('channel_id', $externalId)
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
