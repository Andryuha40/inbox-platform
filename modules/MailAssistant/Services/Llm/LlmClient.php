<?php

namespace Modules\MailAssistant\Services\Llm;

/**
 * Всё, что остальной модуль знает о языковой модели.
 *
 * Смена провайдера — это другая реализация этого интерфейса или другие настройки
 * у OpenAiCompatibleClient. Разбор писем, сводки и ответы на вопросы при этом
 * не меняются.
 */
interface LlmClient
{
    /**
     * Свободный текстовый ответ.
     *
     * @throws LlmException
     */
    public function complete(string $system, string $user, array $options = []): LlmResult;

    /**
     * Ответ строго по JSON-схеме, разобранный — в LlmResult::$json.
     *
     * @throws LlmException если модель вернула не JSON, отказалась отвечать
     *                      или ответ обрезан по лимиту токенов
     */
    public function completeJson(string $system, string $user, string $schemaName, array $schema, array $options = []): LlmResult;
}
