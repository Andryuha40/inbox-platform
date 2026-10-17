@extends('layouts.app')

@section('title', 'Списки получателей')

@section('content')
<div class="bc-wrap">
    @component('broadcasts::partials.head', ['tab' => 'lists'])
    @endcomponent

    <div class="bc-card">
        <form method="POST" action="{{ route('broadcasts.lists.store') }}" class="bc-actions">
            {{ csrf_field() }}
            <input class="form-control" name="name" maxlength="191" required placeholder="Название нового списка, например «Ученики 2026»" style="max-width:420px">
            <button type="submit" class="btn btn-primary">Создать список</button>
        </form>
    </div>

    @if (!count($lists))
        <div class="bc-card bc-empty">Списков пока нет. Создайте первый — потом в него можно вставить адреса, загрузить файл или взять всех из переписки.</div>
    @else
        <div class="bc-card" style="padding:6px 10px">
            <table class="bc-table">
                <thead><tr><th>Список</th><th>Всего</th><th>С почтой</th><th>Доступны в Telegram</th><th></th></tr></thead>
                <tbody>
                    @foreach ($lists as $l)
                        <tr>
                            <td><a href="{{ route('broadcasts.lists.show', ['id' => $l->id]) }}"><strong>{{ $l->name }}</strong></a></td>
                            <td>{{ $l->total }}</td>
                            <td>{{ $l->with_email }}</td>
                            <td>{{ $l->with_telegram }}</td>
                            <td class="text-right"><a href="{{ route('broadcasts.create', ['list_id' => $l->id]) }}">Рассылка по списку →</a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
