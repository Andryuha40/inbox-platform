@php
    $maUser = Auth::user();
    $maActive = strpos((string) Route::currentRouteName(), 'mailassistant.') === 0;
@endphp
@if ($maUser && (\Modules\MailAssistant\Services\Settings::isEnabled() || $maUser->isAdmin()))
    <li class="{{ $maActive ? 'active' : '' }}"><a href="{{ route('mailassistant.index') }}">ИИ-помощник</a></li>
@endif
