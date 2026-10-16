<?php

namespace Modules\Channels\Services;

use App\Option;

/**
 * Настройки драйвера: токен, выбранный ящик, секрет вебхука.
 *
 * Отдельный помощник нужен ради одного: токен мессенджера — это полный доступ
 * к переписке компании, и он не должен лежать в базе открытым текстом. Драйверу
 * достаточно вызвать secret()/setSecret(), остальное здесь.
 *
 *     ChannelSettings::setSecret('telegram', 'token', $token);
 *     $token = ChannelSettings::secret('telegram', 'token');
 */
class ChannelSettings
{
    private static function key(string $driverKey, string $name): string
    {
        return 'channels.'.$driverKey.'.'.$name;
    }

    /** Обычное значение: ящик, имя бота, признак включения. */
    public static function get(string $driverKey, string $name, string $default = ''): string
    {
        $value = (string) Option::get(self::key($driverKey, $name), $default);

        return $value !== '' ? $value : $default;
    }

    public static function set(string $driverKey, string $name, string $value): void
    {
        Option::set(self::key($driverKey, $name), $value);
    }

    /** Секрет хранится зашифрованным и наружу в настройках не показывается. */
    public static function secret(string $driverKey, string $name): string
    {
        $encrypted = self::get($driverKey, $name);
        if ($encrypted === '') {
            return '';
        }
        try {
            return (string) \Helper::decrypt($encrypted);
        } catch (\Throwable $e) {
            // Чаще всего это смена ключа приложения: старое значение уже не расшифровать.
            \Log::error('[channels] не удалось расшифровать '.$name.' канала '.$driverKey.': '.$e->getMessage());

            return '';
        }
    }

    public static function setSecret(string $driverKey, string $name, string $plain): void
    {
        self::set($driverKey, $name, $plain === '' ? '' : \Helper::encrypt($plain));
    }

    public static function hasSecret(string $driverKey, string $name): bool
    {
        return self::get($driverKey, $name) !== '';
    }

    /**
     * Секрет для адреса вебхука. Заводится сам при первом обращении: канал, у которого
     * вебхук открыт всему интернету, — это чужие сообщения в вашей переписке.
     */
    public static function webhookSecret(string $driverKey): string
    {
        $secret = self::secret($driverKey, 'webhook_secret');
        if ($secret === '') {
            $secret = bin2hex(random_bytes(16));
            self::setSecret($driverKey, 'webhook_secret', $secret);
        }

        return $secret;
    }
}
