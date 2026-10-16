<?php

namespace Modules\TaskBoard\Services;

use App\Conversation;
use App\Thread;

/**
 * Доступ к задачам доски.
 *
 * Все выборки идут через visible(): задача из переписки видна только тем, у кого есть
 * доступ к ящику её диалога — как и сама переписка; задачи, заведённые руками, видны всем.
 */
class TaskBoard
{
    public static function columns(): array
    {
        return \DB::table('kanban_columns')->orderBy('position')->orderBy('id')->get()->all();
    }

    public static function isDoneColumn($columnId): bool
    {
        return (bool) \DB::table('kanban_columns')->where('id', $columnId)->value('is_done');
    }

    /** Активные сотрудники — для поля «ответственный». */
    public static function users()
    {
        return \App\User::where('status', \App\User::STATUS_ACTIVE)->orderBy('first_name')->orderBy('last_name')->get();
    }

    public static function visible($user)
    {
        $mailboxIds = $user->mailboxesIdsCanView() ?: [0];

        return \DB::table('kanban_tasks as k')
            ->leftJoin('conversations as c', 'c.id', '=', 'k.conversation_id')
            ->leftJoin('users as u', 'u.id', '=', 'k.assignee_id')
            ->where(function ($q) use ($mailboxIds) {
                $q->whereNull('k.conversation_id')->orWhereIn('c.mailbox_id', $mailboxIds);
            })
            ->select('k.*', 'c.number as conv_number', 'c.subject as conv_subject', 'c.type as conv_type',
                     'c.channel as conv_channel', 'c.mailbox_id',
                     \DB::raw("TRIM(CONCAT_WS(' ', u.first_name, u.last_name)) AS assignee_name"));
    }

    public static function find($user, int $id)
    {
        return self::visible($user)->where('k.id', $id)->first();
    }

    /** Можно ли привязать задачу к диалогу: только если у сотрудника есть доступ к его ящику. */
    public static function canUseConversation($user, $conversationId): bool
    {
        if (!$conversationId) {
            return true;
        }
        $mailboxId = \DB::table('conversations')->where('id', $conversationId)->value('mailbox_id');

        return $mailboxId && $user->hasAccessToMailbox($mailboxId);
    }

    public static function nextPosition($columnId): int
    {
        return (int) \DB::table('kanban_tasks')->where('column_id', $columnId)->max('position') + 1;
    }

    /**
     * Переносит задачу в колонку на позицию (с нуля) и пересчитывает порядок в колонке без дыр.
     * Колонка «выполнено» ставит отметку о выполнении, любая другая — снимает.
     */
    public static function move(int $taskId, int $columnId, int $position): void
    {
        \DB::transaction(function () use ($taskId, $columnId, $position) {
            $ids = \DB::table('kanban_tasks')
                ->where('column_id', $columnId)->where('id', '!=', $taskId)
                ->orderBy('position')->orderBy('id')->pluck('id')->all();
            $position = max(0, min($position, count($ids)));
            array_splice($ids, $position, 0, [$taskId]);

            $task = \DB::table('kanban_tasks')->where('id', $taskId)->first();
            $done = self::isDoneColumn($columnId);
            \DB::table('kanban_tasks')->where('id', $taskId)->update([
                'column_id'  => $columnId,
                'done_at'    => $done ? ($task->done_at ?: now()) : null,
                'updated_at' => now(),
            ]);
            foreach ($ids as $i => $id) {
                \DB::table('kanban_tasks')->where('id', $id)->update(['position' => $i + 1]);
            }
        });
    }

    /** Откуда задача: «вручную», «почта» или название канала мессенджера. */
    public static function sourceLabel($task): string
    {
        if (!$task->conversation_id) {
            return 'вручную';
        }
        if ($task->conv_channel !== null && $task->conv_channel !== '') {
            $name = trim((string) Conversation::channelCodeToName($task->conv_channel));

            return $name !== '' ? $name : 'мессенджер';
        }

        return (int) $task->conv_type === Conversation::TYPE_EMAIL ? 'почта' : 'переписка';
    }

    /**
     * Заготовка задачи из одного сообщения: суть — его текст, в описании — откуда оно.
     * Для мессенджера, где тема диалога ничего не говорит («Telegram: Иван»).
     */
    public static function draftFromThread(int $conversationId, int $threadId): array
    {
        $thread = Thread::where('conversation_id', $conversationId)->where('id', $threadId)->first();
        if (!$thread) {
            return self::draftFromConversation($conversationId);
        }
        $text = trim(preg_replace('/[ \t\x{00A0}\x{200B}]+/u', ' ', (string) $thread->getBodyAsText()) ?? '');
        $text = trim(preg_replace("/\n{3,}/", "\n\n", $text) ?? '');
        if (in_array($text, ['Файл без подписи', 'Файлы без подписи'], true)) {
            $text = '';
        }

        $conversation = Conversation::find($conversationId);
        $who = '';
        if ((int) $thread->type === Thread::TYPE_CUSTOMER && $conversation && $conversation->customer) {
            $who = trim((string) $conversation->customer->getFullName(true));
        } elseif ($thread->created_by_user_id) {
            $who = trim((string) optional(\App\User::find($thread->created_by_user_id))->getFullName());
        }

        $firstLine = trim((string) strtok($text, "\n"));
        $title = $firstLine !== ''
            ? (mb_strlen($firstLine) > 80 ? rtrim(mb_substr($firstLine, 0, 79)).'…' : $firstLine)
            : 'Сообщение'.($who !== '' ? ' от '.$who : '');

        $source = $conversation ? self::sourceLabel((object) [
            'conversation_id' => $conversationId,
            'conv_channel'    => $conversation->channel,
            'conv_type'       => $conversation->type,
        ]) : '';
        $when = $thread->created_at ? $thread->created_at->format('d.m.Y H:i') : '';
        $meta = implode(', ', array_filter([$who, $source, $when], 'strlen'));

        return [
            'title'       => mb_substr($title, 0, 255),
            'description' => mb_substr(($text !== '' ? $text."\n\n" : '').($meta !== '' ? '— '.$meta : ''), 0, 5000),
        ];
    }

    /**
     * Заготовка задачи из диалога. Суть берётся из разбора ИИ-помощника, если модуль стоит
     * и письмо уже разобрано; иначе — начало последнего сообщения собеседника.
     */
    public static function draftFromConversation(int $conversationId): array
    {
        $c = \DB::table('conversations')->where('id', $conversationId)->first();
        if (!$c) {
            return [];
        }

        $description = '';
        if (\Schema::hasTable('mailassistant_annotations')) {
            $description = (string) \DB::table('mailassistant_annotations')
                ->where('conversation_id', $conversationId)->where('status', 'ok')
                ->orderBy('mail_date', 'desc')->value('summary');
        }
        if ($description === '') {
            $thread = Thread::where('conversation_id', $conversationId)
                ->whereIn('type', [Thread::TYPE_CUSTOMER, Thread::TYPE_CHAT])
                ->orderBy('created_at', 'desc')->first();
            if ($thread) {
                $description = mb_substr(trim((string) $thread->getBodyAsText()), 0, 500);
            }
        }

        $title = trim((string) $c->subject) !== ''
            ? $c->subject
            : 'Сообщение от '.($c->customer_email ?: 'клиента');

        return ['title' => mb_substr($title, 0, 255), 'description' => $description];
    }
}
