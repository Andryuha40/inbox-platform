<?php

namespace Modules\Channels\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\Channels\Services\ChannelRegistry;
use Modules\Channels\Services\Messenger;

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

    /** Служебный ли это ящик бота или другого подключения канала. */
    private static function servesChannel(int $mailboxId): bool
    {
        try {
            return $mailboxId && in_array($mailboxId, ChannelRegistry::channelMailboxIds(), true);
        } catch (\Throwable $e) {
            // Сломанный драйвер не должен мешать показу панели.
            \Log::error('[channels] проверка ящика канала: '.$e->getMessage());

            return false;
        }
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

        // Раздел «Мессенджеры» в верхнем меню — перед «Задачами» (у них приоритет 20).
        \Eventy::addAction('menu.append', function () {
            try {
                // Пункт виден, как только установлен хотя бы один мессенджер: администратору
                // нужно куда-то зайти, чтобы добавить первого бота.
                if (ChannelRegistry::classes()) {
                    echo view(self::ALIAS.'::partials.menu')->render();
                }
            } catch (\Throwable $e) {
                \Log::error('[channels] пункт меню: '.$e->getMessage());
            }
        }, 10, 1);

        // Почта отдельно, мессенджеры отдельно: ящик канала — служебный, писем в нём нет,
        // и в списке почтовых ящиков (меню «Почта» и панель) ему не место. Переписка
        // из него живёт в разделе «Мессенджеры». В «Управление → Почтовые ящики» он
        // остаётся: там его права и настройки.
        $hideChannelMailboxes = function ($mailboxes) {
            try {
                $ids = ChannelRegistry::channelMailboxIds();
                if (!$ids || !$mailboxes) {
                    return $mailboxes;
                }

                return $mailboxes->reject(function ($m) use ($ids) {
                    return in_array((int) $m->id, $ids, true);
                })->values();
            } catch (\Throwable $e) {
                \Log::error('[channels] скрытие ящика канала: '.$e->getMessage());

                return $mailboxes;
            }
        };
        \Eventy::addFilter('menu.mailboxes', $hideChannelMailboxes, 20, 1);
        \Eventy::addFilter('dashboard.mailboxes', $hideChannelMailboxes, 20, 1);

        // Ссылки на чат из уведомлений, поиска и истории клиента ведут в почтовое окно
        // диалога. Чат из мессенджера открываем в разделе «Мессенджеры». Почтовое окно
        // (назначение, задачи, история) открывается оттуда кнопкой «Карточка»: она ставит
        // в сессии отметку, и пока человек работает в карточке, его не уводим. Параметром
        // в адресе это не сделать — ядро по пути несколько раз перенаправляет диалог
        // (уточняет папку, «Назначенные» → «Мои») и отбрасывает лишние параметры.
        \Eventy::addAction('conversation.view.start', function ($conversation, $request = null) {
            if (!$conversation || !(int) $conversation->channel) {
                return;
            }
            if (session(Messenger::CARD_SESSION.$conversation->id)) {
                return;
            }
            if (!ChannelRegistry::byCode((int) $conversation->channel)
                || (int) $conversation->state !== \App\Conversation::STATE_PUBLISHED
                || ($request && ($request->ajax() || !$request->isMethod('get')))) {
                return;
            }
            throw new \Illuminate\Http\Exceptions\HttpResponseException(
                redirect()->route('channels.messenger.chat', ['id' => $conversation->id])
            );
        }, 20, 2);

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
