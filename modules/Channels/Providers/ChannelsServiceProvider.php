<?php

namespace Modules\Channels\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\Channels\Services\ChannelRegistry;

/**
 * Каналы связи кроме почты.
 *
 * Сам модуль не умеет ни один мессенджер — он даёт драйверам общее место:
 * адрес вебхука, приём сообщения в переписку, название канала в интерфейсе
 * и вкладку настроек со списком подключённого. Драйвер — отдельный модуль,
 * см. docs/channels.md.
 */
class ChannelsServiceProvider extends ServiceProvider
{
    const ALIAS = 'channels';
    const SECTION = 'channels';

    protected $defer = false;

    public function boot()
    {
        $this->loadViewsFrom(__DIR__.'/../Resources/views', self::ALIAS);
        $this->registerHooks();
    }

    public function register()
    {
    }

    private function registerHooks()
    {
        // Название канала в карточке диалога: ядро хранит только числовой код.
        \Eventy::addFilter('channel.name', function ($name, $channel) {
            $driver = ChannelRegistry::byCode((int) $channel);

            return $driver ? $driver::title() : $name;
        }, 20, 2);

        \Eventy::addFilter('settings.sections', function ($sections) {
            $sections[self::SECTION] = ['title' => 'Каналы', 'icon' => 'comment', 'order' => 850];

            return $sections;
        }, 20, 1);

        // На раздел с пустым набором настроек ядро отвечает 404 — отдаём заглушку.
        \Eventy::addFilter('settings.section_settings', function ($settings, $section) {
            return $section === self::SECTION ? ['channels_section' => '1'] : $settings;
        }, 20, 2);

        \Eventy::addFilter('settings.view', function ($view, $section) {
            return $section === self::SECTION ? self::ALIAS.'::settings' : $view;
        }, 20, 2);
    }
}
