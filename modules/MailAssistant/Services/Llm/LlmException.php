<?php

namespace Modules\MailAssistant\Services\Llm;

class LlmException extends \RuntimeException
{
    /** До провайдера не достучались: сеть, DNS, таймаут. */
    const NETWORK = 'network';

    /** Провайдер ответил ошибкой: ключ, лимиты, регион, неверная модель. */
    const HTTP = 'http';

    /** Ответ пришёл, но не тот: не JSON, обрезан лимитом, модель отказалась. */
    const BAD_OUTPUT = 'bad_output';

    public $kind = self::BAD_OUTPUT;

    /** HTTP-статус ответа провайдера; 0 — если до HTTP-ответа не дошло. */
    public $status = 0;

    public static function network(string $message, ?\Throwable $previous = null): self
    {
        $e = new self($message, 0, $previous);
        $e->kind = self::NETWORK;

        return $e;
    }

    public static function http(int $status, string $message): self
    {
        $e = new self($message);
        $e->kind = self::HTTP;
        $e->status = $status;

        return $e;
    }

    public static function badOutput(string $message): self
    {
        return new self($message);
    }

    /**
     * Провайдер недоступен целиком — следующие запросы упадут так же,
     * повторять и продолжать пачку бессмысленно.
     */
    public function providerDown(): bool
    {
        return $this->kind !== self::BAD_OUTPUT;
    }
}
