<?php

namespace Modules\MailAssistant\Services;

use Modules\MailAssistant\Services\Llm\LlmResult;

/**
 * Журнал обращений к модели: расход токенов и ошибки по каждой модели.
 * Пишем только метаданные — тексты писем, вопросы и ключи сюда не попадают.
 */
class CallLog
{
    public static function ok(string $purpose, string $promptVersion, LlmResult $r, ?int $userId = null)
    {
        self::write([
            'user_id'           => $userId,
            'purpose'           => $purpose,
            'model'             => $r->model,
            'prompt_version'    => $promptVersion,
            'prompt_tokens'     => $r->promptTokens,
            'completion_tokens' => $r->completionTokens,
            'duration_ms'       => $r->durationMs,
            'status'            => 'ok',
        ]);
    }

    public static function error(string $purpose, string $promptVersion, \Throwable $e, ?int $userId = null)
    {
        self::write([
            'user_id'        => $userId,
            'purpose'        => $purpose,
            'model'          => Settings::get('model'),
            'prompt_version' => $promptVersion,
            'status'         => 'error',
            'error'          => mb_substr($e->getMessage(), 0, 500),
        ]);
    }

    private static function write(array $row)
    {
        $row['provider'] = Settings::get('provider');
        $row['created_at'] = now();
        try {
            \DB::table('mailassistant_calls')->insert($row);
        } catch (\Throwable $e) {
            // Журнал не должен ронять основную работу.
            \Log::error('[mailassistant] не удалось записать журнал: '.$e->getMessage());
        }
    }
}
