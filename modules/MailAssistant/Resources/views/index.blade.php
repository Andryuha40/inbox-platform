@extends('layouts.app')

@section('title', 'ИИ-помощник по почте')

@section('content')
<div class="container">
    <div class="flexy-container">
        <div class="flexy-item">
            <span class="heading">ИИ-помощник по почте</span>
        </div>
        @if ($isAdmin)
            <div class="flexy-item margin-left">
                <a href="{{ route('mailassistant.settings') }}" class="btn btn-bordered">Настройки модели</a>
            </div>
        @endif
        <div class="flexy-block"></div>
    </div>

    @if (!$enabled)
        <div class="alert alert-warning margin-top">
            Помощник выключен или ещё не настроен.
            @if ($isAdmin)
                <a href="{{ route('mailassistant.settings') }}">Открыть настройки</a>.
            @else
                Обратитесь к администратору.
            @endif
        </div>
    @else
        <div class="margin-top">
            <a href="{{ route('mailassistant.index', ['period' => 'day']) }}"
               class="btn btn-default @if ($period === 'day') active @endif">Сводка за день</a>
            <a href="{{ route('mailassistant.index', ['period' => 'week']) }}"
               class="btn btn-default @if ($period === 'week') active @endif">Сводка за неделю</a>
            @if ($pending)
                <span class="text-help margin-left">Ещё разбираются писем: {{ $pending }}</span>
            @endif
        </div>

        <form method="POST" action="{{ route('mailassistant.ask') }}" class="margin-top">
            {{ csrf_field() }}
            <div class="input-group">
                <input type="text" name="question" class="form-control" maxlength="1000"
                       placeholder="Например: когда поставщик обещал отгрузку ткани?"
                       value="{{ $question }}" autofocus>
                <span class="input-group-btn">
                    <button type="submit" class="btn btn-primary">Спросить</button>
                </span>
            </div>
        </form>

        @if ($error)
            <div class="alert alert-danger margin-top">Модель не ответила: {{ $error }}</div>
        @endif

        @if ($answer)
            <div class="panel panel-default margin-top">
                <div class="panel-heading">
                    Ответ
                    @if (!empty($answer['keywords']))
                        <small class="text-help">
                            — искал: {{ implode(', ', $answer['keywords']) }},
                            за {{ $answer['days'] }} дн., найдено писем: {{ $answer['found'] }}
                        </small>
                    @endif
                </div>
                <div class="panel-body">{!! $answer['html'] !!}</div>
            </div>
        @endif

        @if ($summary)
            <div class="panel panel-default margin-top">
                <div class="panel-heading">
                    {{ $period === 'week' ? 'Сводка за неделю' : 'Сводка за день' }}
                    <small class="text-help">— писем: {{ $summary['count'] }}, составлена в {{ $summary['generated_at'] }}</small>
                </div>
                <div class="panel-body">
                    @if ($summary['count'] == 0)
                        За этот период разобранных писем нет.
                    @else
                        {!! $summary['html'] !!}
                        @if (!empty($summary['truncated']))
                            <p class="text-help margin-top">Сводка оборвана по лимиту длины ответа.</p>
                        @endif
                    @endif
                </div>
            </div>
        @endif

        {{-- Этот блок считается без модели — по готовым пометкам и отметкам о прочтении. --}}
        <div class="panel panel-default margin-top">
            <div class="panel-heading">Стоит открыть — ещё никто не открывал</div>
            <div class="panel-body">
                @include('mailassistant::partials.attention_list', ['attention' => $attention])
            </div>
        </div>

        <p class="text-help margin-top">
            Помощник только пересказывает и подсказывает. Он видит лишь те ящики, к которым у вас есть доступ,
            ничего не отправляет и не удаляет. Отметка «стоит открыть» — подсказка, а не решение.
        </p>
    @endif
</div>
@endsection
