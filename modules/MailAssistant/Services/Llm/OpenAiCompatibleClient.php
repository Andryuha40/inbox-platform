<?php

namespace Modules\MailAssistant\Services\Llm;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;

/**
 * Клиент для любого API в формате OpenAI Chat Completions.
 *
 * Покрывает и OpenAI, и Yandex AI Studio: всё различие между ними в настройках
 * (адрес, схема авторизации, заголовок каталога, имя параметра лимита токенов,
 * поддержка strict в схеме). Пресеты — в Settings::presets().
 */
class OpenAiCompatibleClient implements LlmClient
{
    private $cfg;
    private $http;

    public function __construct(array $cfg, ?Client $http = null)
    {
        $this->cfg = $cfg;
        $options = [
            RequestOptions::CONNECT_TIMEOUT => 10,
            RequestOptions::TIMEOUT         => $cfg['timeout'] ?: 60,
        ];
        // Прокси нужен провайдерам, которые не обслуживают Россию (OpenAI): запросы к ним
        // идут через собственный VPS за границей, а не через системный маршрут виртуалки.
        // Для российских провайдеров поле пустое — запрос идёт напрямую.
        if (!empty($cfg['proxy'])) {
            $options[RequestOptions::PROXY] = $cfg['proxy'];
        }
        $this->http = $http ?: new Client($options);
    }

    public function complete(string $system, string $user, array $options = []): LlmResult
    {
        return $this->send($this->body($system, $user, $options));
    }

    public function completeJson(string $system, string $user, string $schemaName, array $schema, array $options = []): LlmResult
    {
        $format = ['name' => $schemaName, 'schema' => $schema];
        // strict понимает OpenAI; в примерах Яндекса его нет, поэтому это настройка.
        if (!empty($this->cfg['strict_schema'])) {
            $format['strict'] = true;
        }
        $body = $this->body($system, $user, $options);
        $body['response_format'] = ['type' => 'json_schema', 'json_schema' => $format];

        $result = $this->send($body);
        if ($result->truncated) {
            throw LlmException::badOutput('Ответ модели обрезан по лимиту токенов, JSON неполный');
        }
        $decoded = json_decode($result->text, true);
        if (!is_array($decoded)) {
            throw LlmException::badOutput('Модель вернула не JSON: '.mb_substr($result->text, 0, 200));
        }
        $result->json = $decoded;

        return $result;
    }

    private function body(string $system, string $user, array $options): array
    {
        $body = [
            'model'    => $this->cfg['model'],
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $user],
            ],
        ];
        if (!empty($options['max_tokens'])) {
            $body[$this->cfg['max_tokens_param'] ?: 'max_tokens'] = (int) $options['max_tokens'];
        }
        // Температуру передаём, только если её явно попросили: часть новых
        // моделей её не принимает, а запрос без неё совместим со всеми.
        if (isset($options['temperature'])) {
            $body['temperature'] = (float) $options['temperature'];
        }

        return $body;
    }

    private function send(array $body): LlmResult
    {
        $headers = [
            'Authorization' => trim($this->cfg['auth_scheme'].' '.$this->cfg['api_key']),
            'Content-Type'  => 'application/json',
        ];
        if (!empty($this->cfg['project'])) {
            // Yandex AI Studio: идентификатор каталога.
            $headers['OpenAI-Project'] = $this->cfg['project'];
        }

        $started = microtime(true);
        try {
            $response = $this->http->request('POST', $this->cfg['base_url'].'/chat/completions', [
                RequestOptions::HEADERS     => $headers,
                RequestOptions::JSON        => $body,
                RequestOptions::HTTP_ERRORS => false,
            ]);
        } catch (GuzzleException $e) {
            throw LlmException::network('Нет связи с провайдером: '.$e->getMessage(), $e);
        }

        $status = $response->getStatusCode();
        $raw = (string) $response->getBody();
        $data = json_decode($raw, true);

        if ($status >= 400) {
            $msg = $data['error']['message'] ?? mb_substr($raw, 0, 300);
            throw LlmException::http($status, "Провайдер ответил $status: $msg");
        }

        $choice = $data['choices'][0] ?? null;
        $message = $choice['message'] ?? null;
        if (!$message) {
            throw LlmException::badOutput('Неожиданный ответ провайдера: '.mb_substr($raw, 0, 300));
        }
        if (!empty($message['refusal'])) {
            throw LlmException::badOutput('Модель отказалась отвечать: '.$message['refusal']);
        }

        $result = new LlmResult();
        $result->text = (string) ($message['content'] ?? '');
        $result->model = (string) ($data['model'] ?? $this->cfg['model']);
        $result->promptTokens = (int) ($data['usage']['prompt_tokens'] ?? 0);
        $result->completionTokens = (int) ($data['usage']['completion_tokens'] ?? 0);
        $result->durationMs = (int) round((microtime(true) - $started) * 1000);
        $result->truncated = ($choice['finish_reason'] ?? '') === 'length';

        return $result;
    }
}
