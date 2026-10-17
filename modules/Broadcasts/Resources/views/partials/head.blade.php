@include('broadcasts::partials.styles')
<div class="bc-head">
    <h1>Рассылки</h1>
    <div class="bc-tabs">
        <a href="{{ route('broadcasts.index') }}" class="{{ ($tab ?? '') === 'broadcasts' ? 'active' : '' }}">Рассылки</a>
        <a href="{{ route('broadcasts.lists') }}" class="{{ ($tab ?? '') === 'lists' ? 'active' : '' }}">Списки получателей</a>
    </div>
    <span class="bc-spacer"></span>
    {{ $slot ?? '' }}
</div>
