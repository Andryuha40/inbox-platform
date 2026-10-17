@extends('layouts.app')

@section('title', 'Рассылка: '.$b->name)

@section('content')
@php
    $channels = array_filter(['email' => $b->send_email ? 'Почта' : null, 'telegram' => $b->send_telegram ? 'Telegram' : null]);
@endphp
<div class="bc-wrap">
    @component('broadcasts::partials.head', ['tab' => 'broadcasts'])
    @endcomponent

    <div class="bc-card">
        <div class="bc-head" style="margin-bottom:6px">
            <h3 style="margin:0;font-size:18px">{{ $b->name }}</h3>
            <span class="bc-pill {{ $b->status }}" id="bc-status">{{ $statuses[$b->status] ?? $b->status }}</span>
        </div>
        <div class="bc-muted">
            Список «{{ $list ? $list->name : 'удалён' }}»
            @if ($list) · <a href="{{ route('broadcasts.lists.show', ['id' => $list->id]) }}">открыть</a>@endif
            @if ($b->send_email && $mailbox) · письма с {{ $mailbox->email }}@endif
            @if ($account) · {{ \Modules\Broadcasts\Services\Sender::startsChats($account) ? 'аккаунт' : 'бот' }} {{ $account->name }}@endif
        </div>
    </div>

    @if ($b->status === 'draft')
        @php
            $okTotal = ($summary['email']['ok'] ?? 0) + ($summary['telegram']['ok'] ?? 0);
        @endphp
        <div class="bc-card">
            <h3>Кому уйдёт</h3>
            <div class="bc-stats">
                @foreach ($channels as $ch => $title)
                    <div class="bc-stat">
                        <b>{{ $summary[$ch]['ok'] ?? 0 }}</b>
                        {{ $title }}
                        @foreach (($summary[$ch]['skipped'] ?? []) as $reason => $n)
                            <div class="bc-muted">не получат {{ $n }}: {{ $reason }}</div>
                        @endforeach
                    </div>
                @endforeach
            </div>
            @if (!empty($summary['telegram']['skipped']) && $b->send_telegram)
                <p class="bc-muted" style="margin-top:10px">
                    @if ($account && \Modules\Broadcasts\Services\Sender::startsChats($account))
                        Личный аккаунт находит людей по @имени или номеру телефона — без них написать некуда.
                    @else
                        Тем, кто не писал боту, Telegram не даст написать первым. Пригласите их ссылкой
                        <span class="bc-code">{ссылка_на_бота}</span> в письме — после «Запустить» они попадут в рассылку.
                        Или выберите личный аккаунт Telegram: он может написать первым.
                    @endif
                </p>
            @endif
        </div>

        @if ($b->send_email)
            <div class="bc-card">
                <h3>Письмо @if ($sample)<span class="bc-muted" style="font-weight:normal">— так его увидит {{ $sample->name ?: $sample->email }}</span>@endif</h3>
                <div><span class="bc-muted">Тема:</span> {{ $previewSubject }}</div>
                @if (count($emailFiles))
                    <div style="margin-top:4px"><span class="bc-muted">Вложения:</span>
                        @foreach ($emailFiles as $i => $f)
                            <a href="{{ route('broadcasts.file', ['id' => $b->id, 'n' => $i]) }}">{{ $f['name'] }}</a>@if (!$loop->last), @endif
                        @endforeach
                    </div>
                @endif
                {{-- Письмо в отдельной рамке без скриптов: его стили не смешиваются со стилями страницы. --}}
                <iframe sandbox="allow-popups allow-popups-to-escape-sandbox" srcdoc="{{ $previewEmail }}" title="Письмо"
                        style="width:100%;height:560px;border:1px solid #eef2f5;border-radius:6px;margin-top:8px;background:#f4f6f8"></iframe>
            </div>
        @endif
        @if ($b->send_telegram)
            <div class="bc-card">
                <h3>Сообщение в Telegram @if ($sample)<span class="bc-muted" style="font-weight:normal">— так его увидит {{ $sample->name ?: 'первый получатель' }}</span>@endif</h3>
                @php
                    $tgText = trim($previewTelegram.($b->telegram_stop_hint ? "\n\n— Чтобы не получать рассылки, отправьте /stop" : ''));
                @endphp
                <div style="background:#d9e6f4;border-radius:12px;padding:6px;max-width:460px">
                    @if ($b->telegram_image)
                        <img src="{{ route('broadcasts.image', ['id' => $b->id]) }}" alt="" style="display:block;max-width:100%;max-height:320px;border-radius:9px">
                    @endif
                    @if ($tgText !== '')
                        <div style="padding:6px 6px 2px;white-space:pre-wrap">{{ $tgText }}</div>
                    @endif
                </div>
                @if ($b->telegram_image && mb_strlen($tgText) > 1024)
                    <p class="bc-muted" style="margin-top:6px">Текст длиннее 1024 знаков — Telegram пришлёт фото, а следом текст отдельным сообщением.</p>
                @endif
            </div>
        @endif

        <div class="bc-actions">
            <a href="{{ route('broadcasts.edit', ['id' => $b->id]) }}" class="btn btn-default">Изменить</a>
            @if ($b->send_email)
                <form method="POST" action="{{ route('broadcasts.test', ['id' => $b->id]) }}">
                    {{ csrf_field() }}
                    <button type="submit" class="btn btn-default">Пробное письмо себе</button>
                </form>
            @endif
            <button type="button" class="btn btn-primary" id="bc-start-ask" @if (!$okTotal) disabled @endif>Запустить рассылку</button>
            <form method="POST" action="{{ route('broadcasts.start', ['id' => $b->id]) }}" id="bc-start-confirm" style="display:none">
                {{ csrf_field() }}
                <span>Сообщений к отправке: {{ $okTotal }}@if ($b->send_email && $b->send_telegram) (писем {{ $summary['email']['ok'] }}, в Telegram {{ $summary['telegram']['ok'] }})@endif. Отправить? Отменить уже ушедшее будет нельзя.</span>
                <button type="submit" class="btn btn-danger">Да, отправить</button>
            </form>
            <span class="bc-spacer"></span>
            <form method="POST" action="{{ route('broadcasts.destroy', ['id' => $b->id]) }}">
                {{ csrf_field() }}
                <button type="submit" class="btn btn-link" style="color:#b94a48">Удалить черновик</button>
            </form>
        </div>
    @else
        @if ($b->status === 'paused' && !empty($b->pause_reason))
            <div class="alert alert-warning">{{ $b->pause_reason }}</div>
        @endif
        <div class="bc-card">
            <h3>Ход отправки</h3>
            <div class="bc-stats" id="bc-progress">
                @foreach ($channels as $ch => $title)
                    @php
                        $p = $progress[$ch];
                        $total = $p['pending'] + $p['sending'] + $p['sent'] + $p['failed'];
                    @endphp
                    <div class="bc-stat" data-channel="{{ $ch }}" style="min-width:220px">
                        <b><span data-f="sent">{{ $p['sent'] }}</span> из <span data-f="total">{{ $total }}</span></b>
                        {{ $title }}
                        <div class="bc-bar"><span data-f="bar" style="width: {{ $total ? round(($p['sent'] + $p['failed']) * 100 / $total) : 100 }}%"></span></div>
                        <div class="bc-muted">
                            в очереди <span data-f="pending">{{ $p['pending'] + $p['sending'] }}</span> ·
                            ошибок <span data-f="failed">{{ $p['failed'] }}</span> ·
                            пропущено <span data-f="skipped">{{ $p['skipped'] }}</span>
                        </div>
                    </div>
                @endforeach
            </div>
            @if ($b->status === 'running')
                <p class="bc-muted" style="margin-top:10px">
                    @if ($b->send_email)Письма уходят по {{ $b->email_rate }} в минуту.@endif
                    @if ($b->send_telegram && $account)
                        @if (\Modules\Broadcasts\Services\Sender::startsChats($account))
                            Сообщения с личного аккаунта — по 2 в минуту с паузами, чтобы Telegram не счёл их спамом.
                        @else
                            Сообщения в Telegram — до {{ \Modules\Broadcasts\Services\Sender::TELEGRAM_PER_MINUTE }} в минуту.
                        @endif
                    @endif
                    Страницу можно закрыть — отправка идёт на сервере.
                </p>
            @endif
        </div>

        <div class="bc-actions" style="margin-bottom:14px">
            @if ($b->status === 'running')
                <form method="POST" action="{{ route('broadcasts.pause', ['id' => $b->id]) }}">
                    {{ csrf_field() }}
                    <button type="submit" class="btn btn-default">Остановить</button>
                </form>
            @elseif ($b->status === 'paused')
                <form method="POST" action="{{ route('broadcasts.start', ['id' => $b->id]) }}">
                    {{ csrf_field() }}
                    <button type="submit" class="btn btn-primary">Продолжить</button>
                </form>
            @endif
            @if ($b->status !== 'running')
                <form method="POST" action="{{ route('broadcasts.destroy', ['id' => $b->id]) }}">
                    {{ csrf_field() }}
                    <button type="submit" class="btn btn-link" style="color:#b94a48">Удалить из списка рассылок</button>
                </form>
            @endif
        </div>

        @if (count($problems))
            <div class="bc-card" style="padding:6px 10px">
                <h3 style="padding:8px 8px 0">Не получили</h3>
                <table class="bc-table">
                    <thead><tr><th>Кому</th><th>Канал</th><th>Почему</th></tr></thead>
                    <tbody>
                        @foreach ($problems as $d)
                            <tr>
                                <td>{{ $d->name ?: '—' }}@if ($d->channel === 'email' && strpos($d->target, 'contact:') !== 0)<br><span class="bc-muted">{{ $d->target }}</span>@endif</td>
                                <td>{{ $d->channel === 'email' ? 'почта' : 'Telegram' }}</td>
                                <td><span class="bc-pill {{ $d->status === 'failed' ? 'bad' : '' }}">{{ $d->status === 'failed' ? 'ошибка' : 'пропущен' }}</span> {{ $d->error }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    @endif
</div>

<script {!! \Helper::cspNonceAttr() !!}>
(function () {
    var ask = document.getElementById('bc-start-ask');
    if (ask) {
        ask.addEventListener('click', function () {
            ask.style.display = 'none';
            document.getElementById('bc-start-confirm').style.display = 'inline-flex';
            document.getElementById('bc-start-confirm').style.gap = '8px';
            document.getElementById('bc-start-confirm').style.alignItems = 'center';
        });
    }

    // Пока рассылка идёт, цифры обновляются сами.
    var box = document.getElementById('bc-progress');
    if (!box || @json($b->status) !== 'running') { return; }
    var url = @json(route('broadcasts.progress', ['id' => $b->id]));
    var timer = setInterval(function () {
        fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                Object.keys(d.progress || {}).forEach(function (ch) {
                    var el = box.querySelector('[data-channel="' + ch + '"]');
                    if (!el) { return; }
                    var p = d.progress[ch];
                    var total = p.pending + p.sending + p.sent + p.failed;
                    var set = function (f, v) { var x = el.querySelector('[data-f="' + f + '"]'); if (x) { x.textContent = v; } };
                    set('sent', p.sent); set('total', total); set('pending', p.pending + p.sending);
                    set('failed', p.failed); set('skipped', p.skipped);
                    el.querySelector('[data-f="bar"]').style.width = (total ? Math.round((p.sent + p.failed) * 100 / total) : 100) + '%';
                });
                var st = document.getElementById('bc-status');
                st.textContent = d.label;
                st.className = 'bc-pill ' + d.status;
                if (d.status !== 'running') { clearInterval(timer); setTimeout(function () { location.reload(); }, 800); }
            })
            .catch(function () {});
    }, 5000);
})();
</script>
@endsection
