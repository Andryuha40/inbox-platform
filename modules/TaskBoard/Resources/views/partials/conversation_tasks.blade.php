{{-- Задачи по диалогу — блок в правой колонке под клиентом. --}}
<div class="conv-sidebar-block kb-conv-tasks" style="padding: 10px 15px;">
    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
        <strong>Задачи</strong>
        <a href="{{ route('taskboard.create', ['conversation_id' => $conversation->id, 'return' => 'conversation']) }}">+ Создать</a>
    </div>
    @forelse ($tasks as $t)
        @php
            $overdue = $t->due_date && !$t->column_done && $t->due_date < date('Y-m-d');
        @endphp
        <div style="margin-bottom: 6px;">
            <a href="{{ route('taskboard.edit', ['id' => $t->id]) }}" @if ($t->column_done) style="text-decoration: line-through; color: #8a96a0;" @endif>{{ $t->title }}</a>
            <div class="text-help" style="font-size: 12px;">
                {{ $t->column_name }}@if ($t->assignee_name) · {{ $t->assignee_name }}@endif
                @if ($t->due_date)
                    · <span @if ($overdue) style="color: #d9534f; font-weight: 600;" @endif>до {{ date('d.m', strtotime($t->due_date)) }}</span>
                @endif
            </div>
        </div>
    @empty
        <div class="text-help" style="font-size: 12px;">По этому диалогу задач нет.</div>
    @endforelse
</div>
