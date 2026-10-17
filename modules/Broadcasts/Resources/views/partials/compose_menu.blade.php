@php
    // Письмо пишут из почтового ящика, а не из служебного ящика бота или аккаунта мессенджера.
    $bcChannelIds = \Modules\Channels\Services\ChannelRegistry::channelMailboxIds();
    $bcBoxes = auth()->user()->mailboxesCanView(true)->reject(function ($m) use ($bcChannelIds) {
        return in_array((int) $m->id, $bcChannelIds, true);
    })->values();
@endphp
@if (count($bcBoxes) === 1)
    <li><a href="{{ route('conversations.create', ['mailbox_id' => $bcBoxes[0]->id]) }}" title="Новое письмо с {{ $bcBoxes[0]->email }}">&#9993; Написать письмо</a></li>
@elseif (count($bcBoxes) > 1)
    <li class="dropdown">
        <a href="#" class="dropdown-toggle" data-toggle="dropdown" role="button" aria-haspopup="true" aria-expanded="false">&#9993; Написать письмо <span class="caret"></span></a>
        <ul class="dropdown-menu">
            <li class="dropdown-header">С какого ящика</li>
            @foreach ($bcBoxes as $m)
                <li><a href="{{ route('conversations.create', ['mailbox_id' => $m->id]) }}">{{ $m->name }} <span class="text-muted">{{ $m->email }}</span></a></li>
            @endforeach
        </ul>
    </li>
@endif
