@php
    $bcActive = strpos((string) Route::currentRouteName(), 'broadcasts.') === 0;
@endphp
<li class="{{ $bcActive ? 'active' : '' }}"><a href="{{ route('broadcasts.index') }}">Рассылки</a></li>
