@php
    // Письмо пишут из почтового ящика, а не из служебного ящика бота или аккаунта мессенджера.
    $bcChannelIds = \Modules\Channels\Services\ChannelRegistry::channelMailboxIds();
    $bcBoxes = auth()->user()->mailboxesCanView(true)->reject(function ($m) use ($bcChannelIds) {
        return in_array((int) $m->id, $bcChannelIds, true) || !$m->isActive();
    })->values();
@endphp
@if (count($bcBoxes))
    <div class="margin-top" style="text-align:center">
        @if (count($bcBoxes) === 1)
            <a href="{{ route('conversations.create', ['mailbox_id' => $bcBoxes[0]->id]) }}" class="btn btn-primary btn-lg" title="Новое письмо с {{ $bcBoxes[0]->email }}">
                <i class="glyphicon glyphicon-envelope"></i>&nbsp; Написать письмо
            </a>
        @else
            <div class="btn-group">
                <button type="button" class="btn btn-primary btn-lg dropdown-toggle" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                    <i class="glyphicon glyphicon-envelope"></i>&nbsp; Написать письмо <span class="caret"></span>
                </button>
                <ul class="dropdown-menu" style="text-align:left">
                    <li class="dropdown-header">С какого ящика</li>
                    @foreach ($bcBoxes as $m)
                        <li><a href="{{ route('conversations.create', ['mailbox_id' => $m->id]) }}">{{ $m->name }} <span class="text-muted">{{ $m->email }}</span></a></li>
                    @endforeach
                </ul>
            </div>
        @endif
    </div>
@endif
