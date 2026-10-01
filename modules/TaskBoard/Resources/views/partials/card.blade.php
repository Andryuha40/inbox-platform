@php
    $overdue = $t->due_date && !$done && $t->due_date < date('Y-m-d');
@endphp
<div class="kb-card @if ($done) kb-done @endif" draggable="true" data-id="{{ $t->id }}">
    <a class="kb-title" href="{{ route('taskboard.edit', ['id' => $t->id]) }}" draggable="false">{{ $t->title }}</a>
    <div class="kb-meta">
        @if ($t->assignee_name)
            <span><i class="glyphicon glyphicon-user"></i> {{ $t->assignee_name }}</span>
        @endif
        @if ($t->due_date)
            <span class="@if ($overdue) kb-overdue @endif" title="{{ $overdue ? 'Срок прошёл' : 'Срок' }}">
                <i class="glyphicon glyphicon-calendar"></i> {{ date('d.m', strtotime($t->due_date)) }}
            </span>
        @endif
        <span>{{ \Modules\TaskBoard\Services\TaskBoard::sourceLabel($t) }}</span>
        @if ($t->conversation_id)
            <a href="{{ route('conversations.view', ['id' => $t->conversation_id]) }}" target="_blank" draggable="false">диалог #{{ $t->conv_number }}</a>
        @endif
    </div>
</div>
