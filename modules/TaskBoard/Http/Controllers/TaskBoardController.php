<?php

namespace Modules\TaskBoard\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\TaskBoard\Services\TaskBoard;

class TaskBoardController extends Controller
{
    const FILTERS = ['all', 'mine', 'unassigned'];

    public function index(Request $request)
    {
        $user = auth()->user();
        $filter = in_array($request->get('filter'), self::FILTERS, true) ? $request->get('filter') : 'all';

        $q = TaskBoard::visible($user);
        if ($filter === 'mine') {
            $q->where('k.assignee_id', $user->id);
        } elseif ($filter === 'unassigned') {
            $q->whereNull('k.assignee_id');
        }

        return view('taskboard::board', [
            'columns' => TaskBoard::columns(),
            'tasks'   => $q->orderBy('k.position')->orderBy('k.id')->get()->groupBy('column_id'),
            'filter'  => $filter,
        ]);
    }

    public function create(Request $request)
    {
        $user = auth()->user();
        $conversationId = (int) $request->get('conversation_id') ?: null;
        if ($conversationId && !TaskBoard::canUseConversation($user, $conversationId)) {
            abort(403);
        }
        $draft = $conversationId ? TaskBoard::draftFromConversation($conversationId) : [];
        $columns = TaskBoard::columns();
        $columnId = (int) $request->get('column_id');

        return $this->form((object) [
            'id'              => null,
            'title'           => $draft['title'] ?? '',
            'description'     => $draft['description'] ?? '',
            'column_id'       => $columnId ?: ($columns ? $columns[0]->id : null),
            // Задачу из переписки по умолчанию берёт себе тот, кто её завёл.
            'assignee_id'     => $conversationId ? $user->id : null,
            'due_date'        => null,
            'conversation_id' => $conversationId,
            'created_by'      => $user->id,
        ], $request->get('return') === 'conversation');
    }

    public function store(Request $request)
    {
        $user = auth()->user();
        $data = $this->validated($request);
        $conversationId = (int) $request->input('conversation_id') ?: null;
        if ($conversationId && !TaskBoard::canUseConversation($user, $conversationId)) {
            abort(403);
        }

        \DB::table('kanban_tasks')->insert($data + [
            'conversation_id' => $conversationId,
            'position'        => TaskBoard::nextPosition($data['column_id']),
            'source'          => $conversationId ? 'conversation' : 'manual',
            'created_by'      => $user->id,
            'done_at'         => TaskBoard::isDoneColumn($data['column_id']) ? now() : null,
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);
        \Session::flash('flash_success_floating', 'Задача создана');

        if ($conversationId && $request->input('return') === 'conversation') {
            return redirect()->route('conversations.view', ['id' => $conversationId]);
        }

        return redirect()->route('taskboard.index');
    }

    public function edit($id)
    {
        $task = TaskBoard::find(auth()->user(), (int) $id);
        if (!$task) {
            abort(404);
        }

        return $this->form($task, false);
    }

    public function update(Request $request, $id)
    {
        $task = TaskBoard::find(auth()->user(), (int) $id);
        if (!$task) {
            abort(404);
        }
        $data = $this->validated($request);
        $newColumn = $data['column_id'];
        unset($data['column_id']);

        \DB::table('kanban_tasks')->where('id', $task->id)->update($data + ['updated_at' => now()]);
        if ((int) $newColumn !== (int) $task->column_id) {
            // Смена колонки в форме — то же, что перенос карточки в конец колонки.
            TaskBoard::move((int) $task->id, $newColumn, PHP_INT_MAX);
        }
        \Session::flash('flash_success_floating', 'Задача сохранена');

        return redirect()->route('taskboard.index');
    }

    public function destroy($id)
    {
        $user = auth()->user();
        $task = TaskBoard::find($user, (int) $id);
        if (!$task) {
            abort(404);
        }
        if (!$user->isAdmin() && (int) $task->created_by !== (int) $user->id) {
            abort(403);
        }
        \DB::table('kanban_tasks')->where('id', $task->id)->delete();
        \Session::flash('flash_success_floating', 'Задача удалена');

        return redirect()->route('taskboard.index');
    }

    /**
     * Задачи по диалогу и заготовка новой — для окна «Задача» в разделе «Мессенджеры»,
     * чтобы ставить задачу, не уходя из чата. thread_id — задача из конкретного сообщения.
     */
    public function quick(Request $request)
    {
        $user = auth()->user();
        $conversationId = (int) $request->get('conversation_id');
        if (!$conversationId || !TaskBoard::canUseConversation($user, $conversationId)) {
            abort(403);
        }
        $threadId = (int) $request->get('thread_id');
        $draft = $threadId
            ? TaskBoard::draftFromThread($conversationId, $threadId)
            : TaskBoard::draftFromConversation($conversationId);

        return response()->json([
            'draft'   => $draft + ['title' => '', 'description' => ''],
            'columns' => array_map(function ($c) {
                return ['id' => (int) $c->id, 'name' => (string) $c->name, 'done' => (bool) $c->is_done];
            }, TaskBoard::columns()),
            'users'   => TaskBoard::users()->map(function ($u) {
                return ['id' => (int) $u->id, 'name' => trim($u->getFullName())];
            })->values()->all(),
            'me'      => (int) $user->id,
            'tasks'   => $this->tasksOf($user, $conversationId),
            'board'   => route('taskboard.index'),
        ]);
    }

    public function quickStore(Request $request)
    {
        $user = auth()->user();
        $conversationId = (int) $request->input('conversation_id');
        if (!$conversationId || !TaskBoard::canUseConversation($user, $conversationId)) {
            abort(403);
        }
        $data = $this->validated($request);
        \DB::table('kanban_tasks')->insert($data + [
            'conversation_id' => $conversationId,
            'position'        => TaskBoard::nextPosition($data['column_id']),
            'source'          => 'conversation',
            'created_by'      => $user->id,
            'done_at'         => TaskBoard::isDoneColumn($data['column_id']) ? now() : null,
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        return response()->json(['ok' => true, 'tasks' => $this->tasksOf($user, $conversationId)]);
    }

    private function tasksOf($user, int $conversationId): array
    {
        return TaskBoard::visible($user)
            ->where('k.conversation_id', $conversationId)
            ->join('kanban_columns as col', 'col.id', '=', 'k.column_id')
            ->addSelect('col.name as column_name', 'col.is_done as column_done')
            ->orderBy('k.id')
            ->get()
            ->map(function ($t) {
                return [
                    'id'       => (int) $t->id,
                    'title'    => (string) $t->title,
                    'column'   => (string) $t->column_name,
                    'done'     => (bool) $t->column_done,
                    'assignee' => (string) $t->assignee_name,
                    'due'      => $t->due_date ? date('d.m.Y', strtotime($t->due_date)) : '',
                    'url'      => route('taskboard.edit', ['id' => $t->id]),
                ];
            })->values()->all();
    }

    /** Перенос карточки мышью. Отвечает JSON, чтобы доска не перезагружалась. */
    public function move(Request $request, $id)
    {
        $task = TaskBoard::find(auth()->user(), (int) $id);
        $columnId = (int) $request->input('column_id');
        if (!$task || !\DB::table('kanban_columns')->where('id', $columnId)->exists()) {
            return response()->json(['ok' => false, 'error' => 'задача или колонка не найдена']);
        }
        TaskBoard::move((int) $task->id, $columnId, (int) $request->input('position'));

        return response()->json(['ok' => true, 'done' => TaskBoard::isDoneColumn($columnId)]);
    }

    private function validated(Request $request): array
    {
        // Пустые поля формы приходят пустыми строками — для «необязательных» это null.
        $request->merge([
            'assignee_id' => $request->input('assignee_id') ?: null,
            'due_date'    => $request->input('due_date') ?: null,
        ]);
        $v = $request->validate([
            'title'       => 'required|string|max:255',
            'description' => 'nullable|string|max:5000',
            'column_id'   => 'required|integer|exists:kanban_columns,id',
            'assignee_id' => 'nullable|integer|exists:users,id',
            'due_date'    => 'nullable|date',
        ]);

        return [
            'title'       => trim($v['title']),
            'description' => trim((string) ($v['description'] ?? '')),
            'column_id'   => (int) $v['column_id'],
            'assignee_id' => !empty($v['assignee_id']) ? (int) $v['assignee_id'] : null,
            'due_date'    => $v['due_date'] ?? null,
        ];
    }

    private function form($task, bool $returnToConversation)
    {
        $user = auth()->user();

        return view('taskboard::form', [
            'task'                 => $task,
            'columns'              => TaskBoard::columns(),
            'users'                => TaskBoard::users(),
            'conversation'         => $task->conversation_id ? \App\Conversation::find($task->conversation_id) : null,
            'returnToConversation' => $returnToConversation,
            'canDelete'            => $task->id && ($user->isAdmin() || (int) $task->created_by === (int) $user->id),
        ]);
    }
}
