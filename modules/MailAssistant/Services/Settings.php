<?php

namespace Modules\MailAssistant\Services;

/**
 * Настройки подключения к модели.
 *
 * Хранятся в таблице options FreeScout. Ключ API — зашифрованным тем же APP_KEY,
 * что и пароли почтовых ящиков, и в интерфейс обратно не выводится.
 * Смена провайдера или модели — это смена настроек на странице модуля.
 */
class Settings
{
    const PREFIX = 'mailassistant.';

    /**
     * Готовые наборы параметров. Выбор пресета только заполняет поля формы,
     * каждое поле можно поправить руками.
     */
    public static function presets(): array
    {
        return [
            'openai' => [
                'label'            => 'OpenAI (ChatGPT)',
                'base_url'         => 'https://api.openai.com/v1',
                'auth_scheme'      => 'Bearer',
                'max_tokens_param' => 'max_completion_tokens',
                'strict_schema'    => '1',
                'model'            => 'gpt-4.1',
            ],
            'yandex' => [
                'label'            => 'Yandex AI Studio (YandexGPT)',
                'base_url'         => 'https://ai.api.cloud.yandex.net/v1',
                'auth_scheme'      => 'Api-Key',
                'max_tokens_param' => 'max_tokens',
                'strict_schema'    => '0',
                'model'            => 'gpt://FOLDER_ID/yandexgpt/rc',
            ],
            'custom' => [
                'label'            => 'Другой OpenAI-совместимый',
                'base_url'         => '',
                'auth_scheme'      => 'Bearer',
                'max_tokens_param' => 'max_tokens',
                'strict_schema'    => '0',
                'model'            => '',
            ],
        ];
    }

    /** Поля, которые хранятся открытым текстом. Ключ API — отдельно, см. apiKey(). */
    public static function fields(): array
    {
        return ['enabled', 'provider', 'base_url', 'model', 'auth_scheme', 'project',
                'max_tokens_param', 'strict_schema', 'timeout', 'company_profile', 'proxy'];
    }

    public static function get(string $key, $default = '')
    {
        $value = \App\Option::get(self::PREFIX.$key, $default);

        return $value === false || $value === null ? $default : $value;
    }

    public static function set(string $key, $value)
    {
        \App\Option::set(self::PREFIX.$key, (string) $value);
    }

    public static function apiKey(): string
    {
        $encrypted = self::get('api_key', '');
        if ($encrypted === '') {
            return '';
        }
        try {
            $plain = \Helper::decrypt($encrypted);
        } catch (\Throwable $e) {
            return '';
        }

        return is_string($plain) ? $plain : '';
    }

    public static function setApiKey(string $plain)
    {
        self::set('api_key', $plain === '' ? '' : \Helper::encrypt($plain));
    }

    public static function hasApiKey(): bool
    {
        return self::get('api_key', '') !== '';
    }

    public static function isEnabled(): bool
    {
        return self::get('enabled', '0') === '1'
            && self::get('base_url') !== ''
            && self::get('model') !== ''
            && self::hasApiKey();
    }

    /** Всё, что нужно клиенту модели, одним массивом. */
    public static function connection(): array
    {
        return [
            'provider'         => self::get('provider', 'openai'),
            'base_url'         => rtrim((string) self::get('base_url'), '/'),
            'model'            => (string) self::get('model'),
            'api_key'          => self::apiKey(),
            'auth_scheme'      => (string) self::get('auth_scheme', 'Bearer'),
            'project'          => (string) self::get('project'),
            'max_tokens_param' => (string) self::get('max_tokens_param', 'max_tokens'),
            'strict_schema'    => self::get('strict_schema', '0') === '1',
            'timeout'          => (int) self::get('timeout', '60') ?: 60,
            'proxy'            => trim((string) self::get('proxy')),
        ];
    }

    /**
     * Прокси для запросов к модели: пусто или адрес со схемой http, https, socks5, socks5h.
     * Пусто — запросы идут напрямую.
     */
    public static function isValidProxy(string $value): bool
    {
        return $value === ''
            || (bool) preg_match('~^(https?|socks5h?)://[A-Za-z0-9.\-]+(:\d{1,5})?/?$~i', $value);
    }
}
