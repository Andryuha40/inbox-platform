{{-- Список «стоит открыть — ещё никто не открывал». Считается без модели, по готовым пометкам. --}}
@if (count($attention))
    <ul class="list-unstyled">
        @foreach ($attention as $item)
            <li class="margin-bottom">
                <a href="{{ route('conversations.view', ['id' => $item->conversation_id]) }}" target="_blank">
                    {{ $item->subject ?: '(без темы)' }}
                </a>
                <span class="text-help">
                    — {{ $item->who }},
                    {{ \Modules\MailAssistant\Services\Channels::label($item->conv_type, $item->channel) }},
                    {{ $item->mailbox_name }}, {{ date('d.m H:i', strtotime($item->mail_date)) }}
                </span>
                <div>{{ $item->summary }}</div>
                @if ($item->attention_reason)
                    <div class="text-help">Почему: {{ $item->attention_reason }}</div>
                @endif
            </li>
        @endforeach
    </ul>
@else
    <div class="text-help">Всё, что помощник отметил, уже открывали.</div>
@endif
