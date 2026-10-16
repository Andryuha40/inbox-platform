<?php

namespace Modules\Channels\Services;

use Modules\Channels\Contracts\ChannelDriver;
use Modules\Channels\Entities\ChannelAccount;

/**
 * Установленные драйверы каналов и их подключения.
 *
 * Сам модуль Channels не содержит ни одного драйвера — он только даёт им общее место:
 * адрес вебхука, разбор входящих в переписку, раздел «Мессенджеры» и настройки.
 * Драйвер — отдельный модуль, который объявляет себя фильтром channels.drivers.
 * Подключений у драйвера может быть несколько (несколько ботов) — см. ChannelAccount.
 */
class ChannelRegistry
{
    /**
     * Допустимые коды каналов.
     *
     * Поле канала в базе ядра однобайтовое (tinyint unsigned), поэтому больше 255
     * туда не влезет: код 998 молча превратится в 255, и сообщения разных каналов
     * смешаются в одной переписке. Нижняя граница — чтобы не столкнуться с каналами
     * самого ядра и покупных модулей.
     */
    const MIN_CODE = 100;
    const MAX_CODE = 255;

    /** @var string[]|null [ключ => класс] */
    private static $classes = null;

    /** @var ChannelAccount[]|null */
    private static $accounts = null;

    /** Установленные драйверы: [ключ => класс]. Сломанные пропускаются с записью в журнал. */
    public static function classes(): array
    {
        if (self::$classes !== null) {
            return self::$classes;
        }

        $out = [];
        foreach ((array) \Eventy::filter('channels.drivers', []) as $class) {
            try {
                if (!is_string($class) || !class_exists($class)) {
                    \Log::error('[channels] драйвер не найден: '.(is_string($class) ? $class : gettype($class)));
                    continue;
                }
                if (!in_array(ChannelDriver::class, class_implements($class) ?: [], true)) {
                    \Log::error('[channels] драйвер '.$class.' не реализует ChannelDriver');
                    continue;
                }
                $code = (int) $class::code();
                if ($code < self::MIN_CODE || $code > self::MAX_CODE) {
                    \Log::error('[channels] драйвер '.$class.' объявил код '.$code
                        .', допустимы '.self::MIN_CODE.'–'.self::MAX_CODE.' — пропущен');
                    continue;
                }
                $key = $class::key();
                if (isset($out[$key])) {
                    \Log::error('[channels] два драйвера с ключом '.$key.', второй пропущен: '.$class);
                    continue;
                }
                $out[$key] = $class;
            } catch (\Throwable $e) {
                // Сломанный драйвер не должен ронять настройки и приём почты.
                \Log::error('[channels] драйвер '.(is_string($class) ? $class : '?').': '.$e->getMessage());
            }
        }

        return self::$classes = $out;
    }

    /** Драйверы без подключения — для названия, кода и формы «добавить». [ключ => драйвер] */
    public static function all(): array
    {
        $out = [];
        foreach (self::classes() as $key => $class) {
            $out[$key] = new $class();
        }

        return $out;
    }

    public static function find(string $key): ?ChannelDriver
    {
        $class = self::classes()[$key] ?? null;

        return $class ? new $class() : null;
    }

    public static function byCode(int $code): ?ChannelDriver
    {
        foreach (self::classes() as $class) {
            if ((int) $class::code() === $code) {
                return new $class();
            }
        }

        return null;
    }

    /**
     * Подключения установленных драйверов. Подключения удалённого модуля не показываются:
     * говорить от их имени уже некому.
     *
     * @return ChannelAccount[]
     */
    public static function accounts(): array
    {
        if (self::$accounts === null) {
            self::$accounts = [];
            try {
                $keys = array_keys(self::classes());
                if ($keys) {
                    self::$accounts = ChannelAccount::whereIn('driver', $keys)->orderBy('id')->get()->all();
                }
            } catch (\Throwable $e) {
                // Таблицы ещё нет — модуль обновлён, а миграция не прошла.
                \Log::error('[channels] список подключений: '.$e->getMessage());
            }
        }

        return self::$accounts;
    }

    /** Сбросить запомненное на время запроса: после добавления или смены подключения. */
    public static function forget(): void
    {
        self::$classes = null;
        self::$accounts = null;
    }

    public static function account(int $id): ?ChannelAccount
    {
        foreach (self::accounts() as $a) {
            if ((int) $a->id === $id) {
                return $a;
            }
        }

        return null;
    }

    /** Драйвер, работающий от имени подключения. */
    public static function driverFor(ChannelAccount $account): ?ChannelDriver
    {
        $class = self::classes()[$account->driver] ?? null;
        if (!$class) {
            return null;
        }
        $driver = new $class();
        $driver->setAccount($account);

        return $driver;
    }

    /** Подключение, которому принадлежит ящик. */
    public static function accountForMailbox(int $mailboxId): ?ChannelAccount
    {
        foreach (self::accounts() as $a) {
            if ((int) $a->mailbox_id === $mailboxId) {
                return $a;
            }
        }

        return null;
    }

    /** Драйвер, через который отвечать в этом диалоге: по ящику диалога. */
    public static function driverForConversation($conversation): ?ChannelDriver
    {
        $account = $conversation ? self::accountForMailbox((int) $conversation->mailbox_id) : null;

        return $account ? self::driverFor($account) : null;
    }

    /** Служебные ящики всех подключений — им не место среди почты. */
    public static function channelMailboxIds(): array
    {
        $ids = [];
        foreach (self::accounts() as $a) {
            if ($a->mailbox_id) {
                $ids[] = (int) $a->mailbox_id;
            }
        }

        return $ids;
    }
}
