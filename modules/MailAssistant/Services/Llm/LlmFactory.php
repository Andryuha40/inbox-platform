<?php

namespace Modules\MailAssistant\Services\Llm;

use Modules\MailAssistant\Services\Settings;

class LlmFactory
{
    public static function make(): LlmClient
    {
        // Все поддерживаемые сейчас провайдеры говорят на протоколе OpenAI.
        // GigaChat со своей OAuth-авторизацией появится здесь отдельной
        // реализацией LlmClient, остальной модуль этого не заметит.
        return new OpenAiCompatibleClient(Settings::connection());
    }
}
