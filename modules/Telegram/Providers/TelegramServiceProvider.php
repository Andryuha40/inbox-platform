<?php

namespace Modules\Telegram\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\Channels\Services\Outgoing;
use Modules\Telegram\Services\TelegramDriver;
use Modules\Telegram\Services\TelegramUserDriver;

/**
 * Канал Telegram. Вся общая механика — приём в переписку, защита от повторов,
 * несколько ботов, их добавление и настройки, заметка о недоставленном ответе —
 * живёт в модуле Channels; здесь только то, что знает про сам Telegram.
 */
class TelegramServiceProvider extends ServiceProvider
{
    protected $defer = false;

    public function boot()
    {
        // Драйвер объявляет себя общему модулю каналов.
        \Eventy::addFilter('channels.drivers', function ($drivers) {
            $drivers[] = TelegramDriver::class;
            // Личный аккаунт — только там, где на сервере включён его шлюз: иначе
            // в «Подключить» был бы вариант, который заведомо не сработает.
            if (TelegramUserDriver::available()) {
                $drivers[] = TelegramUserDriver::class;
            }

            return $drivers;
        }, 20, 1);

        // Ответ сотрудника в диалоге-чате уходит в Telegram через бота или аккаунт этого чата.
        Outgoing::listen(TelegramDriver::class);
        Outgoing::listen(TelegramUserDriver::class);
    }

    public function register()
    {
    }
}
