<?php

namespace Modules\MailAssistant\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\MailAssistant\Console\AnnotateCommand;
use Modules\MailAssistant\Services\ReadTracker;
use Modules\MailAssistant\Services\Settings;

class MailAssistantServiceProvider extends ServiceProvider
{
    /** Страницы, внизу которых показывается окно помощника: главная и список диалогов ящика. */
    const DOCK_ROUTES = ['dashboard', 'mailboxes.view', 'mailboxes.view.folder'];

    protected $defer = false;

    public function boot()
    {
        $this->loadViewsFrom(__DIR__.'/../Resources/views', 'mailassistant');
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        $this->registerHooks();
    }

    public function register()
    {
        $this->commands([AnnotateCommand::class]);
    }

    private function registerHooks()
    {
        // Фоновый разбор сообщений — отдельно от приёма почты (требование спецификации:
        // недоступность модели не блокирует получение и отправку).
        \Eventy::addFilter('schedule', function ($schedule) {
            $schedule->command('mailassistant:annotate')->everyFiveMinutes()->withoutOverlapping();

            return $schedule;
        }, 20, 1);

        // FreeScout не хранит, что сотрудник открыл диалог, — записываем сами.
        \Eventy::addAction('conversation.view.start', function ($conversation, $request = null) {
            $user = auth()->user();
            if (!$user || !$conversation) {
                return;
            }
            try {
                ReadTracker::markRead($user->id, $conversation->id);
            } catch (\Throwable $e) {
                // Отметка прочтения не должна мешать открыть диалог.
                \Log::error('[mailassistant] отметка прочтения: '.$e->getMessage());
            }
        }, 20, 2);

        // Пункт в верхнем меню.
        \Eventy::addAction('menu.append', function () {
            echo view('mailassistant::partials.menu')->render();
        }, 20, 1);

        // Окно помощника внизу страниц с ящиками.
        \Eventy::addAction('layout.body_bottom', function () {
            $this->renderDock();
        }, 20, 1);
    }

    private function renderDock()
    {
        if (!in_array(\Route::currentRouteName(), self::DOCK_ROUTES, true)) {
            return;
        }
        $user = auth()->user();
        if (!$user) {
            return;
        }
        $enabled = Settings::isEnabled();
        // Ненастроенный помощник показываем только администратору — со ссылкой на настройки.
        if (!$enabled && !$user->isAdmin()) {
            return;
        }

        // На странице ящика окно по умолчанию работает с этим ящиком.
        $mailbox = null;
        $id = (int) request()->route('id');
        if ($id && $user->hasAccessToMailbox($id)) {
            $mailbox = \App\Mailbox::find($id);
        }

        try {
            echo view('mailassistant::partials.dock', [
                'enabled' => $enabled,
                'mailbox' => $mailbox,
                // Переписка этого сотрудника: панель открывается там же, где её оставили.
                'history' => $enabled ? \Modules\MailAssistant\Services\ChatHistory::recent($user->id) : [],
            ])->render();
        } catch (\Throwable $e) {
            // Сбой окна не должен ронять страницу с ящиками.
            \Log::error('[mailassistant] окно помощника: '.$e->getMessage());
        }
    }
}
