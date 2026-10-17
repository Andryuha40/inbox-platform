<?php

namespace Modules\Telegram\Services;

use GuzzleHttp\Client;

/**
 * Связь со шлюзом личного аккаунта Telegram (контейнер tguser, см. tguser/app.py).
 *
 * Шлюз держит постоянное соединение с Telegram и живёт отдельно от приложения. Наружу
 * он не открыт; запросы к нему подписаны ключом, который шлюз сам создаёт при первом
 * запуске в общем томе — приложение читает его из /data/tguser/token.
 */
class UserGate
{
    const TOKEN_FILE = '/data/tguser/token';

    /** Адрес шлюза во внутренней сети docker. */
    public static function url(): string
    {
        $url = getenv('TGUSER_URL');

        return rtrim($url ? (string) $url : 'http://tguser:8080', '/');
    }

    public static function token(): string
    {
        $file = getenv('TGUSER_TOKEN_FILE') ?: self::TOKEN_FILE;

        return is_readable($file) ? trim((string) @file_get_contents($file)) : '';
    }

    /** Шлюз установлен: ключ есть только там, где шлюз хоть раз запускался. */
    public static function installed(): bool
    {
        return self::token() !== '';
    }

    /**
     * Запрос к шлюзу. Всегда возвращает массив с ok; при неудаче — error (код)
     * и message (причина для человека).
     */
    public static function call(string $method, string $path, array $data = [], int $timeout = 60): array
    {
        $token = self::token();
        if ($token === '') {
            return ['ok' => false, 'error' => 'gate_missing',
                    'message' => 'на сервере не включена служба личного аккаунта Telegram'];
        }
        try {
            $client = new Client(['timeout' => $timeout, 'connect_timeout' => 5, 'http_errors' => false]);
            $options = ['headers' => ['X-Token' => $token, 'Accept' => 'application/json']];
            if ($method !== 'GET') {
                $options['json'] = (object) $data;
            }
            $response = $client->request($method, self::url().$path, $options);
            $result = json_decode((string) $response->getBody(), true);
            if (!is_array($result)) {
                return ['ok' => false, 'error' => 'gate_error', 'message' => 'служба личного аккаунта ответила '.$response->getStatusCode()];
            }

            return $result + ['ok' => false, 'error' => '', 'message' => ''];
        } catch (\Throwable $e) {
            \Log::error('[telegram-user] шлюз '.$path.': '.$e->getMessage());

            return ['ok' => false, 'error' => 'gate_down',
                    'message' => 'служба личного аккаунта Telegram не отвечает — она запущена на сервере?'];
        }
    }
}
