<?php

namespace Modules\Telegram\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\Channels\Services\Outgoing;
use Modules\Telegram\Services\TelegramDriver;

/**
 * Канал Telegram. Вся общая механика — приём в переписку, защита от повторов,
 * заметка о недоставленном ответе — живёт в модуле Channels; здесь только то,
 * что знает про сам Telegram.
 */
class TelegramServiceProvider extends ServiceProvider
{
    const ALIAS = 'telegram';
    const SECTION = 'telegram';

    protected $defer = false;

    public function boot()
    {
        $this->loadViewsFrom(__DIR__.'/../Resources/views', self::ALIAS);

        // Драйвер объявляет себя общему модулю каналов.
        \Eventy::addFilter('channels.drivers', function ($drivers) {
            $drivers[] = TelegramDriver::class;

            return $drivers;
        }, 20, 1);

        // Ответ сотрудника в диалоге-чате уходит в Telegram: отбор сообщений,
        // разбор разметки и заметка при неудаче уже внутри Outgoing.
        Outgoing::listen(TelegramDriver::class);

        \Eventy::addFilter('settings.sections', function ($sections) {
            $sections[self::SECTION] = ['title' => 'Telegram', 'icon' => 'send', 'order' => 860];

            return $sections;
        }, 20, 1);

        // На раздел с пустым набором настроек ядро отвечает 404 — отдаём заглушку.
        \Eventy::addFilter('settings.section_settings', function ($settings, $section) {
            return $section === self::SECTION ? ['telegram_section' => '1'] : $settings;
        }, 20, 2);

        \Eventy::addFilter('settings.view', function ($view, $section) {
            return $section === self::SECTION ? self::ALIAS.'::settings' : $view;
        }, 20, 2);
    }

    public function register()
    {
    }
}
