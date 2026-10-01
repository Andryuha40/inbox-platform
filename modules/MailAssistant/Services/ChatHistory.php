<?php

namespace Modules\MailAssistant\Services;

use Illuminate\Support\Facades\DB;

/**
 * История переписки сотрудника с помощником.
 *
 * Любая ошибка обращения к таблице гасится: помощник должен отвечать и без истории.
 * Так же это переживает промежуток между выкаткой файлов и применением миграции.
 */
class ChatHistory
{
    const TABLE = 'mailassistant_messages';

    /** Сколько последних пар «вопрос — ответ» показываем и храним на человека. */
    const KEEP = 100;

    /** Последние записи этого сотрудника, в порядке разговора: старые сверху. */
    public static function recent($userId, $limit = 30)
    {
        try {
            return DB::table(self::TABLE)
                ->where('user_id', (int) $userId)
                ->orderBy('id', 'desc')
                ->limit((int) $limit)
                ->get()
                ->reverse()
                ->values()
                ->all();
        } catch (\Throwable $e) {
            \Log::error('[mailassistant] история: '.$e->getMessage());

            return [];
        }
    }

    /** Сохранить показанный ответ. Возвращает время записи для показа в панели. */
    public static function add($userId, $mailboxId, $prompt, array $answer)
    {
        $now = now();
        try {
            DB::table(self::TABLE)->insert([
                'user_id'    => (int) $userId,
                'mailbox_id' => $mailboxId ? (int) $mailboxId : null,
                'prompt'     => mb_substr((string) $prompt, 0, 1000),
                'title'      => mb_substr((string) ($answer['title'] ?? ''), 0, 300),
                'note'       => mb_substr((string) ($answer['note'] ?? ''), 0, 500),
                'html'       => (string) ($answer['html'] ?? ''),
                'created_at' => $now,
            ]);
            self::prune($userId);
        } catch (\Throwable $e) {
            \Log::error('[mailassistant] история, запись: '.$e->getMessage());
        }

        return $now->format('H:i');
    }

    public static function clear($userId)
    {
        try {
            DB::table(self::TABLE)->where('user_id', (int) $userId)->delete();

            return true;
        } catch (\Throwable $e) {
            \Log::error('[mailassistant] история, очистка: '.$e->getMessage());

            return false;
        }
    }

    /** Оставляем последние KEEP записей: переписка не должна расти в базе без предела. */
    private static function prune($userId)
    {
        $edge = DB::table(self::TABLE)
            ->where('user_id', (int) $userId)
            ->orderBy('id', 'desc')
            ->offset(self::KEEP)
            ->limit(1)
            ->value('id');

        if ($edge) {
            DB::table(self::TABLE)->where('user_id', (int) $userId)->where('id', '<=', $edge)->delete();
        }
    }
}
