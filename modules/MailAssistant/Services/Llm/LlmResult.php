<?php

namespace Modules\MailAssistant\Services\Llm;

class LlmResult
{
    public $text = '';

    /** Разобранный ответ для completeJson(). */
    public $json = null;

    /** Модель, которая реально ответила: её пишем в журнал рядом с prompt_version. */
    public $model = '';

    public $promptTokens = 0;
    public $completionTokens = 0;
    public $durationMs = 0;

    /** Ответ оборван лимитом токенов. */
    public $truncated = false;
}
