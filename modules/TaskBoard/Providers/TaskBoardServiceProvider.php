<?php

namespace Modules\TaskBoard\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\TaskBoard\Services\TaskBoard;

class TaskBoardServiceProvider extends ServiceProvider
{
    protected $defer = false;

    public function boot()
    {
        $this->loadViewsFrom(__DIR__.'/../Resources/views', 'taskboard');
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        $this->registerHooks();
    }

    public function register()
    {
    }

    private function registerHooks()
    {
        // Пункт «Задачи» в верхнем меню.
        \Eventy::addAction('menu.append', function () {
            $this->safely(function () {
                echo view('taskboard::partials.menu')->render();
            });
        }, 20, 1);

        // Значок «Создать задачу» в панели действий диалога — и для писем, и для мессенджеров.
        \Eventy::addAction('conversation.action_buttons', function ($conversation, $mailbox = null) {
            $this->safely(function () use ($conversation) {
                echo view('taskboard::partials.conversation_button', ['conversation' => $conversation])->render();
            });
        }, 20, 2);

        // Задачи по диалогу — в правой колонке под клиентом.
        \Eventy::addAction('conversation.after_prev_convs', function ($customer, $conversation = null, $mailbox = null) {
            $this->safely(function () use ($conversation) {
                $user = auth()->user();
                if (!$user || !$conversation) {
                    return;
                }
                $tasks = TaskBoard::visible($user)
                    ->where('k.conversation_id', $conversation->id)
                    ->join('kanban_columns as col', 'col.id', '=', 'k.column_id')
                    ->addSelect('col.name as column_name', 'col.is_done as column_done')
                    ->orderBy('k.id')
                    ->get();
                echo view('taskboard::partials.conversation_tasks', [
                    'conversation' => $conversation,
                    'tasks'        => $tasks,
                ])->render();
            });
        }, 20, 3);
    }

    /** Сбой модуля не должен ронять меню или страницу диалога. */
    private function safely(callable $fn)
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            \Log::error('[taskboard] '.$e->getMessage());
        }
    }
}
