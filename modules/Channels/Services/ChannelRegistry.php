<?php

namespace Modules\Channels\Services;

use Modules\Channels\Contracts\ChannelDriver;

/**
 * Список подключённых драйверов каналов.
 *
 * Сам модуль Channels не содержит ни одного драйвера — он только даёт им общее место:
 * адрес вебхука, разбор входящих в переписку, название канала в интерфейсе и вкладку
 * настроек. Драйвер — отдельный модуль, который объявляет себя фильтром channels.drivers.
 */
class ChannelRegistry
{
    /** @var ChannelDriver[]|null */
    private static $drivers = null;

    /** @return ChannelDriver[] */
    public static function all(): array
    {
        if (self::$drivers !== null) {
            return self::$drivers;
        }

        $classes = (array) \Eventy::filter('channels.drivers', []);
        $drivers = [];
        foreach ($classes as $class) {
            try {
                if (!is_string($class) || !class_exists($class)) {
                    \Log::error('[channels] драйвер не найден: '.(is_string($class) ? $class : gettype($class)));
                    continue;
                }
                if (!in_array(ChannelDriver::class, class_implements($class) ?: [], true)) {
                    \Log::error('[channels] драйвер '.$class.' не реализует ChannelDriver');
                    continue;
                }
                $driver = new $class();
                $key = $driver::key();
                if (isset($drivers[$key])) {
                    \Log::error('[channels] два драйвера с ключом '.$key.', второй пропущен: '.$class);
                    continue;
                }
                $drivers[$key] = $driver;
            } catch (\Throwable $e) {
                // Сломанный драйвер не должен ронять настройки и приём почты.
                \Log::error('[channels] драйвер '.(is_string($class) ? $class : '?').': '.$e->getMessage());
            }
        }
        self::$drivers = $drivers;

        return $drivers;
    }

    public static function find(string $key): ?ChannelDriver
    {
        return self::all()[$key] ?? null;
    }

    public static function byCode(int $code): ?ChannelDriver
    {
        foreach (self::all() as $driver) {
            if ($driver::code() === $code) {
                return $driver;
            }
        }

        return null;
    }

    /** Адрес, который вписывают в настройках мессенджера. */
    public static function webhookUrl(string $key): string
    {
        return rtrim((string) config('app.url'), '/').'/channels/webhook/'.$key;
    }
}
