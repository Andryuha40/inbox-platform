@extends('layouts.app')

@section('title', 'Рассылки')

@section('content')
<div class="bc-wrap">
    @component('broadcasts::partials.head', ['tab' => 'broadcasts'])
        @if ($hasLists)
            <a href="{{ route('broadcasts.create') }}" class="btn btn-primary">+ Новая рассылка</a>
        @endif
    @endcomponent

    @if (!$hasLists)
        <div class="bc-card bc-empty">
            <p>Сначала нужен список получателей — кому отправлять.</p>
            <a href="{{ route('broadcasts.lists') }}" class="btn btn-primary">Создать список</a>
        </div>
    @elseif (!count($broadcasts))
        <div class="bc-card bc-empty">
            <p>Рассылок пока нет.</p>
            <a href="{{ route('broadcasts.create') }}" class="btn btn-primary">+ Новая рассылка</a>
        </div>
    @else
        <div class="bc-card" style="padding:6px 10px">
            <table class="bc-table">
                <thead>
                    <tr>
                        <th>Рассылка</th>
                        <th class="bc-hide-sm">Куда</th>
                        <th>Статус</th>
                        <th>Отправлено</th>
                        <th class="bc-hide-sm">Создана</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($broadcasts as $b)
                        @php
                            $p = $progress[$b->id];
                            $total = 0; $sent = 0; $failed = 0;
                            foreach ($p as $ch) { $total += $ch['pending'] + $ch['sending'] + $ch['sent'] + $ch['failed']; $sent += $ch['sent']; $failed += $ch['failed']; }
                        @endphp
                        <tr>
                            <td>
                                <a href="{{ route('broadcasts.show', ['id' => $b->id]) }}"><strong>{{ $b->name }}</strong></a><br>
                                <span class="bc-muted">список «{{ $b->list_name ?: 'удалён' }}»</span>
                            </td>
                            <td class="bc-hide-sm">
                                {{ implode(' + ', array_filter([$b->send_email ? 'почта' : '', $b->send_telegram ? 'Telegram' : ''])) }}
                            </td>
                            <td><span class="bc-pill {{ $b->status }}">{{ $statuses[$b->status] ?? $b->status }}</span></td>
                            <td>
                                @if ($b->status === 'draft')
                                    <span class="bc-muted">—</span>
                                @else
                                    {{ $sent }} из {{ $total }}@if ($failed) · <span class="text-danger">ошибок {{ $failed }}</span>@endif
                                    <div class="bc-bar"><span style="width: {{ $total ? round(($sent + $failed) * 100 / $total) : 100 }}%"></span></div>
                                @endif
                            </td>
                            <td class="bc-hide-sm bc-muted">{{ \Carbon\Carbon::parse($b->created_at)->format('d.m.Y H:i') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
