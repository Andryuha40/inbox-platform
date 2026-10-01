@php
    $tbActive = strpos((string) Route::currentRouteName(), 'taskboard.') === 0;
@endphp
<li class="{{ $tbActive ? 'active' : '' }}"><a href="{{ route('taskboard.index') }}">Задачи</a></li>
