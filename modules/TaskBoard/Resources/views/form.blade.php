@extends('layouts.app')

@section('title', $task->id ? 'Задача' : 'Новая задача')

@section('content')
<div class="container">
    <div class="flexy-container">
        <div class="flexy-item">
            <span class="heading">{{ $task->id ? 'Задача' : 'Новая задача' }}</span>
        </div>
        <div class="flexy-item margin-left">
            <a href="{{ route('taskboard.index') }}" class="btn btn-bordered">К доске</a>
        </div>
        <div class="flexy-block"></div>
    </div>

    @if ($errors->any())
        <div class="alert alert-danger margin-top">
            @foreach ($errors->all() as $message)
                <div>{{ $message }}</div>
            @endforeach
        </div>
    @endif

    <form method="POST" class="form-horizontal margin-top"
          action="{{ $task->id ? route('taskboard.update', ['id' => $task->id]) : route('taskboard.store') }}">
        {{ csrf_field() }}
        @if (!$task->id)
            <input type="hidden" name="conversation_id" value="{{ $task->conversation_id ?? '' }}">
            <input type="hidden" name="return" value="{{ $returnToConversation ? 'conversation' : 'board' }}">
        @endif

        @if ($conversation)
            <div class="form-group">
                <label class="col-sm-2 control-label">Из переписки</label>
                <div class="col-sm-8">
                    <p class="form-control-static">
                        <a href="{{ route('conversations.view', ['id' => $conversation->id]) }}" target="_blank">диалог #{{ $conversation->number }}</a>
                        — {{ $conversation->subject ?: '(без темы)' }}@if ($conversation->customer_email), {{ $conversation->customer_email }}@endif
                    </p>
                </div>
            </div>
        @endif

        <div class="form-group">
            <label class="col-sm-2 control-label" for="kb-title">Название</label>
            <div class="col-sm-8">
                <input type="text" name="title" id="kb-title" class="form-control" maxlength="255" required autofocus
                       value="{{ old('title', $task->title) }}">
            </div>
        </div>

        <div class="form-group">
            <label class="col-sm-2 control-label" for="kb-description">Описание</label>
            <div class="col-sm-8">
                <textarea name="description" id="kb-description" class="form-control" rows="5" maxlength="5000">{{ old('description', $task->description) ?? '' }}</textarea>
            </div>
        </div>

        <div class="form-group">
            <label class="col-sm-2 control-label" for="kb-column">Колонка</label>
            <div class="col-sm-4">
                <select name="column_id" id="kb-column" class="form-control">
                    @foreach ($columns as $col)
                        <option value="{{ $col->id }}" @if ((int) old('column_id', $task->column_id) === (int) $col->id) selected @endif>{{ $col->name }}</option>
                    @endforeach
                </select>
            </div>
        </div>

        <div class="form-group">
            <label class="col-sm-2 control-label" for="kb-assignee">Ответственный</label>
            <div class="col-sm-4">
                <select name="assignee_id" id="kb-assignee" class="form-control">
                    <option value="">— не назначен</option>
                    @foreach ($users as $u)
                        <option value="{{ $u->id }}" @if ((int) old('assignee_id', $task->assignee_id) === (int) $u->id) selected @endif>{{ $u->getFullName() }}</option>
                    @endforeach
                </select>
            </div>
        </div>

        <div class="form-group">
            <label class="col-sm-2 control-label" for="kb-due">Срок</label>
            <div class="col-sm-3">
                <input type="date" name="due_date" id="kb-due" class="form-control" value="{{ old('due_date', $task->due_date) ?? '' }}">
            </div>
        </div>

        <div class="form-group">
            <div class="col-sm-8 col-sm-offset-2">
                <button type="submit" class="btn btn-primary">{{ $task->id ? 'Сохранить' : 'Создать задачу' }}</button>
                @if ($conversation && !$task->id && $returnToConversation)
                    <a href="{{ route('conversations.view', ['id' => $conversation->id]) }}" class="btn btn-link">Отмена</a>
                @else
                    <a href="{{ route('taskboard.index') }}" class="btn btn-link">Отмена</a>
                @endif
            </div>
        </div>
    </form>

    @if ($canDelete)
        <form method="POST" action="{{ route('taskboard.destroy', ['id' => $task->id]) }}" id="kb-delete" class="form-horizontal">
            {{ csrf_field() }}
            <div class="form-group">
                <div class="col-sm-8 col-sm-offset-2">
                    <button type="submit" class="btn btn-link text-danger">Удалить задачу</button>
                </div>
            </div>
        </form>
    @endif
</div>
@endsection

@section('javascript')
    @parent
    var kbDelete = document.getElementById('kb-delete');
    if (kbDelete) {
        kbDelete.addEventListener('submit', function (e) {
            if (!window.confirm('Удалить задачу? Это нельзя отменить.')) {
                e.preventDefault();
            }
        });
    }
@endsection
