@php
    $chMenuActive = strpos((string) Route::currentRouteName(), 'channels.messenger') === 0;
    $chMenuWaiting = \Modules\Channels\Services\Messenger::waitingCount(auth()->user());
@endphp
<li class="{{ $chMenuActive ? 'active' : '' }}">
    <a href="{{ route('channels.messenger') }}">Мессенджеры<span class="ch-menu-badge" id="ch-menu-badge" @if (!$chMenuWaiting) hidden @endif>{{ $chMenuWaiting }}</span></a>
</li>
