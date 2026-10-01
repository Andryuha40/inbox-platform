@extends('layouts.app')

@section('title', 'Задачи')

@section('content')
<style>
    .kb-wrap { padding: 15px; }
    .kb-toolbar { display: flex; align-items: center; gap: 12px; margin-bottom: 12px; flex-wrap: wrap; }
    .kb-toolbar .heading { font-size: 20px; }
    .kb-board { display: flex; gap: 12px; align-items: flex-start; overflow-x: auto; padding-bottom: 10px; }
    .kb-col { flex: 0 0 280px; background: #f1f4f7; border-radius: 6px; display: flex; flex-direction: column;
              max-height: calc(100vh - 170px); }
    .kb-col-head { padding: 10px 12px; font-weight: 600; display: flex; justify-content: space-between; }
    .kb-col-head .kb-count { color: #72808e; font-weight: normal; }
    .kb-list { padding: 0 8px 8px; min-height: 60px; overflow-y: auto; flex: 1; }
    .kb-card { background: #fff; border: 1px solid #dde3e8; border-radius: 5px; padding: 8px 10px;
               margin-bottom: 8px; cursor: grab; }
    .kb-card:hover { border-color: #b9c4cd; }
    .kb-card.kb-dragging { opacity: .5; }
    .kb-card .kb-title { font-weight: 500; display: block; margin-bottom: 4px; color: #2a3b47; }
    .kb-card .kb-meta { font-size: 12px; color: #72808e; display: flex; flex-wrap: wrap; gap: 8px; }
    .kb-card.kb-done .kb-title { text-decoration: line-through; color: #8a96a0; }
    .kb-overdue { color: #d9534f; font-weight: 600; }
    .kb-add { display: block; padding: 6px 12px 10px; color: #72808e; }
    .kb-error { display: none; }
</style>

<div class="kb-wrap">
    <div class="kb-toolbar">
        <span class="heading">Задачи</span>
        <a href="{{ route('taskboard.create') }}" class="btn btn-primary btn-sm">+ Новая задача</a>
        <div class="btn-group btn-group-sm">
            <a href="{{ route('taskboard.index') }}" class="btn btn-default @if ($filter === 'all') active @endif">Все</a>
            <a href="{{ route('taskboard.index', ['filter' => 'mine']) }}" class="btn btn-default @if ($filter === 'mine') active @endif">Мои</a>
            <a href="{{ route('taskboard.index', ['filter' => 'unassigned']) }}" class="btn btn-default @if ($filter === 'unassigned') active @endif">Без ответственного</a>
        </div>
        <span class="text-help">
            Карточки переносятся мышью. Задачу из письма или сообщения создаёт значок
            «Создать задачу» в панели диалога.
        </span>
    </div>

    <div class="alert alert-danger kb-error" id="kb-error"></div>

    <div class="kb-board">
        @foreach ($columns as $col)
            @php
                $list = $tasks->get($col->id, collect());
            @endphp
            <div class="kb-col">
                <div class="kb-col-head">
                    <span>{{ $col->name }}</span>
                    <span class="kb-count" data-count-for="{{ $col->id }}">{{ count($list) }}</span>
                </div>
                <div class="kb-list" data-column="{{ $col->id }}" data-done="{{ $col->is_done ? 1 : 0 }}">
                    @foreach ($list as $t)
                        @include('taskboard::partials.card', ['t' => $t, 'done' => (bool) $col->is_done])
                    @endforeach
                </div>
                <a class="kb-add" href="{{ route('taskboard.create', ['column_id' => $col->id]) }}">+ Добавить</a>
            </div>
        @endforeach
    </div>
</div>
@endsection

@section('javascript')
    @parent
    (function () {
        var tokenMeta = document.querySelector('meta[name="csrf-token"]');
        var token = tokenMeta ? tokenMeta.getAttribute('content') : '';
        var moveUrl = {!! json_encode(route('taskboard.move', ['id' => '__ID__'])) !!};
        var errorBox = document.getElementById('kb-error');
        var dragged = null;
        var origin = null;
        var dropped = false;

        function showError(text) {
            errorBox.textContent = text + ' Доска сейчас обновится.';
            errorBox.style.display = 'block';
            setTimeout(function () { window.location.reload(); }, 2500);
        }

        function recount() {
            document.querySelectorAll('.kb-list').forEach(function (list) {
                var counter = document.querySelector('[data-count-for="' + list.dataset.column + '"]');
                if (counter) {
                    counter.textContent = list.querySelectorAll('.kb-card').length;
                }
            });
        }

        // Карточка, перед которой встанет перетаскиваемая: первая, чья середина ниже курсора.
        function cardAfter(list, y) {
            var cards = Array.prototype.slice.call(list.querySelectorAll('.kb-card:not(.kb-dragging)'));
            for (var i = 0; i < cards.length; i++) {
                var box = cards[i].getBoundingClientRect();
                if (y < box.top + box.height / 2) {
                    return cards[i];
                }
            }
            return null;
        }

        document.querySelectorAll('.kb-card').forEach(function (card) {
            card.addEventListener('dragstart', function (e) {
                dragged = card;
                dropped = false;
                origin = { parent: card.parentNode, next: card.nextSibling };
                card.classList.add('kb-dragging');
                e.dataTransfer.effectAllowed = 'move';
                // Без данных Firefox не начинает перетаскивание.
                e.dataTransfer.setData('text/plain', card.dataset.id);
            });
            card.addEventListener('dragend', function () {
                card.classList.remove('kb-dragging');
                // Бросили мимо колонки — возвращаем карточку на место.
                if (!dropped && origin) {
                    origin.parent.insertBefore(card, origin.next);
                    recount();
                }
                dragged = null;
                origin = null;
            });
        });

        document.querySelectorAll('.kb-list').forEach(function (list) {
            list.addEventListener('dragover', function (e) {
                if (!dragged) {
                    return;
                }
                e.preventDefault();
                var after = cardAfter(list, e.clientY);
                if (after) {
                    list.insertBefore(dragged, after);
                } else {
                    list.appendChild(dragged);
                }
            });

            list.addEventListener('drop', function (e) {
                if (!dragged) {
                    return;
                }
                e.preventDefault();
                dropped = true;
                var card = dragged;
                var cards = Array.prototype.slice.call(list.querySelectorAll('.kb-card'));
                card.classList.toggle('kb-done', list.dataset.done === '1');
                recount();

                var body = new URLSearchParams();
                body.append('_token', token);
                body.append('column_id', list.dataset.column);
                body.append('position', cards.indexOf(card));
                fetch(moveUrl.replace('__ID__', card.dataset.id), {
                    method: 'POST',
                    body: body,
                    credentials: 'same-origin',
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
                }).then(function (r) {
                    if (!r.ok) {
                        throw new Error('код ' + r.status);
                    }
                    return r.json();
                }).then(function (r) {
                    if (!r.ok) {
                        showError('Не удалось перенести задачу: ' + (r.error || 'ошибка') + '.');
                    }
                }).catch(function (err) {
                    showError('Не удалось перенести задачу (' + err.message + ').');
                });
            });
        });
    })();
@endsection
