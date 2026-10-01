<?php

namespace Modules\MailAssistant\Services;

/**
 * Учёт того, что сотрудник открыл диалог. FreeScout сам этого не хранит.
 */
class ReadTracker
{
    /** Вызывается из хука conversation.view.start. */
    public static function markRead(int $userId, int $conversationId)
    {
        \DB::table('mailassistant_reads')->updateOrInsert(
            ['user_id' => $userId, 'conversation_id' => $conversationId],
            ['read_at' => now()]
        );
    }

    /**
     * Какие из диалогов кто-нибудь открыл ПОСЛЕ последнего письма клиента.
     *
     * Для общего ящика «открыл любой сотрудник — значит, заметили». Отметки при этом
     * хранятся по каждому пользователю, так что перейти на «каждый сам за себя»
     * можно одним условием в запросе.
     *
     * @return array<int,bool> conversation_id => true
     */
    public static function readSet(array $conversationIds): array
    {
        if (!$conversationIds) {
            return [];
        }
        $ids = \DB::table('mailassistant_reads as r')
            ->join('conversations as c', 'c.id', '=', 'r.conversation_id')
            ->whereIn('r.conversation_id', array_unique($conversationIds))
            ->where(function ($q) {
                $q->whereNull('c.last_customer_reply_at')
                  ->orWhereColumn('r.read_at', '>=', 'c.last_customer_reply_at');
            })
            ->distinct()
            ->pluck('r.conversation_id')
            ->all();

        return array_fill_keys(array_map('intval', $ids), true);
    }
}
