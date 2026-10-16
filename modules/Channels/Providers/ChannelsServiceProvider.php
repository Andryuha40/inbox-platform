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

    /** Обслуживает ли этот ящик какой-нибудь подключённый канал. */
    private static function servesChannel(int $mailboxId): bool
    {
        if (!$mailboxId) {
            return false;
        }
        try {
            foreach (ChannelRegistry::all() as $driver) {
                if ((int) $driver->mailboxId() === $mailboxId) {
                    return true;
                }
            }
        } catch (\Throwable $e) {
            // Сломанный драйвер не должен мешать показу панели.
            \Log::error('[channels] проверка ящика канала: '.$e->getMessage());
        }

        return false;
    }

    private function registerHooks()
    {
        // Вид сообщений из мессенджеров: миниатюра картинки вместо полноразмерной,
        // разворот по нажатию и возможность ответить одним файлом без текста.
        \Eventy::addFilter('stylesheets', function ($styles) {
            $styles[] = '/modules/'.self::ALIAS.'/css/channels.css';

            return $styles;
        }, 20, 1);

        \Eventy::addAction('layout.body_bottom', function () {
            try {
                echo view(self::ALIAS.'::partials.scripts')->render();
            } catch (\Throwable $e) {
                // Доработка интерфейса не должна ронять страницу.
                \Log::error('[channels] скрипт интерфейса: '.$e->getMessage());
            }
        }, 20, 1);

        // Название канала в карточке диалога: ядро хранит только числовой код.
        \Eventy::addFilter('channel.name', function ($name, $channel) {
            $driver = ChannelRegistry::byCode((int) $channel);

            return $driver ? $driver::title() : $name;
        }, 20, 2);

        // Ящик канала ядро считает ненастроенным: у него нет параметров почты, и на панели
        // появляется «Администратор ещё не настроил параметры подключения». Для канала это
        // неправда — сообщения приходят вебхуком, а не по IMAP. Говорим об этом ядру через
        // его же точку расширения, вместо того чтобы прятать предупреждение стилями.
        \Eventy::addFilter('mailbox.in_active', function ($value, $mailbox) {
            return $mailbox && self::servesChannel((int) $mailbox->id) ? true : $value;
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
