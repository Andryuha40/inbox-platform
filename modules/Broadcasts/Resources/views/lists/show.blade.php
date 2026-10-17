@extends('layouts.app')

@section('title', 'Список: '.$list->name)

@section('content')
<div class="bc-wrap">
    @component('broadcasts::partials.head', ['tab' => 'lists'])
        <a href="{{ route('broadcasts.create', ['list_id' => $list->id]) }}" class="btn btn-primary">Рассылка по этому списку</a>
    @endcomponent

    <div class="bc-card">
        <form method="POST" action="{{ route('broadcasts.lists.rename', ['id' => $list->id]) }}" class="bc-actions">
            {{ csrf_field() }}
            <input class="form-control" name="name" maxlength="191" required value="{{ $list->name }}" style="max-width:420px;font-weight:600">
            <button type="submit" class="btn btn-default btn-sm">Переименовать</button>
            <span class="bc-muted">Получателей: {{ count($contacts) }}</span>
        </form>
    </div>

    <div class="row">
        <div class="col-md-7">
            <div class="bc-card">
                <h3>Добавить вручную или файлом</h3>
                <form method="POST" action="{{ route('broadcasts.lists.add', ['id' => $list->id]) }}" enctype="multipart/form-data">
                    {{ csrf_field() }}
                    <textarea class="form-control" name="text" rows="6" placeholder="По человеку на строку: имя, почта, Telegram, телефон&#10;Иван Петров; ivan@mail.ru; @ivanp&#10;Мария, maria@yandex.ru, +7 999 123-45-67&#10;@olga_k"></textarea>
                    <p class="help-block">Поля — через «;», «,» или табуляцию, в любом порядке. Telegram — как @имя или ссылка t.me/имя. Телефон нужен личному аккаунту Telegram: по номеру он находит человека. Можно загрузить таблицу CSV из Excel или Google Таблиц.</p>
                    <div class="bc-actions">
                        <input type="file" name="file" accept=".csv,.txt,text/csv,text/plain">
                        <button type="submit" class="btn btn-primary">Добавить</button>
                    </div>
                </form>
            </div>
        </div>
        <div class="col-md-5">
            <div class="bc-card">
                <h3>Взять из переписки</h3>
                <form method="POST" action="{{ route('broadcasts.lists.import', ['id' => $list->id]) }}">
                    {{ csrf_field() }}
                    <select class="form-control" name="source" required>
                        <option value="">— откуда —</option>
                        @if (count($accounts))
                            <optgroup label="Все, кто писал боту">
                                @foreach ($accounts as $a)
                                    <option value="account:{{ $a->id }}">{{ $a->name }}</option>
                                @endforeach
                            </optgroup>
                        @endif
                        <optgroup label="Все, кто писал в ящик">
                            @foreach ($mailboxes as $m)
                                <option value="mailbox:{{ $m->id }}">{{ $m->name }} ({{ $m->email }})</option>
                            @endforeach
                        </optgroup>
                    </select>
                    <p class="help-block">Повторы не добавятся. Заблокировавшие бота не попадут.</p>
                    <button type="submit" class="btn btn-default">Добавить в список</button>
                </form>
            </div>
        </div>
    </div>

    <div class="bc-note">
        <strong>Telegram.</strong> Бот может написать первым только тому, кто ему уже писал. Кто не писал —
        отправьте ему письмо со ссылкой <span class="bc-code">{ссылка_на_бота}</span>: после «Запустить» он станет доступен
        и в списке появится его Telegram.
        @if ($inviteAccount) Личные ссылки ниже ведут на {{ $inviteAccount->name }}.@endif
    </div>

    @if (!count($contacts))
        <div class="bc-card bc-empty">В списке пока никого.</div>
    @else
        <div class="bc-card" style="padding:6px 10px">
            <table class="bc-table">
                <thead><tr><th>Имя</th><th>Почта</th><th>Telegram</th><th></th></tr></thead>
                <tbody>
                    @foreach ($contacts as $c)
                        @php
                            $known = $c->customer_id ? ($bots[$c->customer_id] ?? collect()) : collect();
                        @endphp
                        <tr>
                            <td>{{ $c->name ?: '—' }}</td>
                            <td>
                                @if ($c->email)
                                    {{ $c->email }}
                                    @if (isset($optEmail[mb_strtolower($c->email)]))<br><span class="bc-pill bad">отписался</span>@endif
                                @else
                                    <span class="bc-muted">—</span>
                                @endif
                            </td>
                            <td>
                                @if ($c->tg_username)<span>{{ '@'.$c->tg_username }}</span><br>@endif
                                @if ($c->phone)<span>+{{ $c->phone }}</span><br>@endif
                                @if (count($known))
                                    @foreach ($known as $k)
                                        @php $acc = $accounts->get($k->account_id); @endphp
                                        @if ($acc)
                                            <span class="bc-pill {{ $k->blocked_at ? 'bad' : 'done' }}" title="{{ $k->blocked_at ? 'заблокировал бота' : 'бот может писать' }}">{{ $acc->name }}{{ $k->blocked_at ? ' · заблокировал' : '' }}</span>
                                        @endif
                                    @endforeach
                                    @if (isset($optTg[(string) $c->customer_id]))<span class="bc-pill bad">/stop</span>@endif
                                @else
                                    <span class="bc-muted">боту не писал</span>
                                    @if ($inviteAccount)
                                        <br><a href="#" class="bc-muted" data-copy="{{ \Modules\Broadcasts\Services\Contacts::inviteLink($c, $inviteAccount) }}">скопировать приглашение</a>
                                    @endif
                                @endif
                            </td>
                            <td class="text-right">
                                <form method="POST" action="{{ route('broadcasts.contacts.destroy', ['id' => $list->id, 'contact' => $c->id]) }}" style="margin:0">
                                    {{ csrf_field() }}
                                    <button type="submit" class="btn btn-link btn-xs" title="Убрать из списка" style="color:#b94a48">&times;</button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <form method="POST" action="{{ route('broadcasts.lists.destroy', ['id' => $list->id]) }}" style="margin-top:10px">
        {{ csrf_field() }}
        <button type="submit" class="btn btn-link" style="color:#b94a48;padding-left:0">Удалить список</button>
        <span class="bc-muted">Отписки сохраняются: они общие для всех списков.</span>
    </form>
</div>

<script {!! \Helper::cspNonceAttr() !!}>
    document.addEventListener('click', function (e) {
        var a = e.target.closest('[data-copy]');
        if (!a) { return; }
        e.preventDefault();
        var link = a.getAttribute('data-copy');
        var done = function () { a.textContent = 'скопировано'; setTimeout(function () { a.textContent = 'скопировать приглашение'; }, 1500); };
        if (navigator.clipboard) { navigator.clipboard.writeText(link).then(done, function () { window.prompt('Ссылка', link); }); }
    });
</script>
@endsection
