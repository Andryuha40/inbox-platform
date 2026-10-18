<?php

namespace Modules\Broadcasts\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\Broadcasts\Console\SendBroadcasts;
use Modules\Broadcasts\Services\Contacts;

/**
 * Рассылки: письма клиентам и сообщения в Telegram по спискам.
 *
 * Отправку ведёт планировщик ядра: раз в минуту команда broadcasts:send отправляет
 * очередную порцию. Так рассылка переживает перезапуск сервера и не упирается
 * в ограничение почты хостинга на число писем в час.
 */
class BroadcastsServiceProvider extends ServiceProvider
{
    const ALIAS = 'broadcasts';

    protected $defer = false;

    public function boot()
    {
        $this->loadViewsFrom(__DIR__.'/../Resources/views', self::ALIAS);
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        $this->commands([SendBroadcasts::class]);

        $this->app->booted(function () {
            $schedule = $this->app->make(\Illuminate\Console\Scheduling\Schedule::class);
            // Без withoutOverlapping: его замок после сбоя висит сутки и молча останавливает
            // рассылки. Двойного отправления нет и без него — каждую строку занимает один запуск.
            $schedule->command('broadcasts:send')->everyMinute();
        });

        // «Написать письмо» — заметной кнопкой на панели управления, для всех сотрудников:
        // штатно новое письмо прячется маленьким значком в карточке ящика, и его не находят.
        \Eventy::addFilter('dashboard.before', function ($html) {
            try {
                if (auth()->user()) {
                    $html .= view(self::ALIAS.'::partials.compose_button')->render();
                }
            } catch (\Throwable $e) {
                \Log::error('[broadcasts] кнопка «Написать письмо»: '.$e->getMessage());
            }

            return $html;
        }, 20, 1);

        // Редактор письма богаче штатного: заголовки, цвет, выравнивание, таблицы.
        \Eventy::addAction('javascript', function () {
            try {
                echo view(self::ALIAS.'::partials.compose_editor')->render();
            } catch (\Throwable $e) {
                \Log::error('[broadcasts] кнопки редактора: '.$e->getMessage());
            }
        }, 20, 1);

        // Пункт «Рассылки» в верхнем меню — для администраторов.
        \Eventy::addAction('menu.append', function () {
            try {
                if (auth()->user() && auth()->user()->isAdmin()) {
                    echo view(self::ALIAS.'::partials.menu')->render();
                }
            } catch (\Throwable $e) {
                \Log::error('[broadcasts] пункт меню: '.$e->getMessage());
            }
        }, 15, 1);

        // Человек написал боту: /stop — отписка, /start — снова подписан, /start c<код> —
        // пришёл по личной ссылке-приглашению из письма; @имя — привязка к списку.
        \Eventy::addAction('channels.message_received', function ($conversation, $message, $account = null) {
            try {
                Contacts::onMessage($conversation, (array) $message, $account);
            } catch (\Throwable $e) {
                \Log::error('[broadcasts] входящее сообщение: '.$e->getMessage());
            }
        }, 20, 3);
    }

    public function register()
    {
    }
}
