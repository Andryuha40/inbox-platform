@php
    use Modules\Channels\Services\ChannelRegistry;

    $drivers = [];
    try {
        foreach (ChannelRegistry::all() as $key => $driver) {
            $drivers[] = [
                'key'        => $key,
                'title'      => $driver::title(),
                'code'       => $driver::code(),
                'configured' => (bool) $driver->isConfigured(),
                'mailbox'    => $driver->mailboxId() ? \App\Mailbox::find($driver->mailboxId()) : null,
                'url'        => ChannelRegistry::webhookUrl($key),
            ];
        }
    } catch (\Throwable $e) {
        \Log::error('[channels] список каналов: '.$e->getMessage());
    }
@endphp

<p>
    Почта настраивается в разделе «Ящики». Здесь — остальные каналы: мессенджеры,
    формы на сайте и всё, что приносит сообщения снаружи.
</p>

@if (count($drivers))
    <table class="table">
        <thead>
            <tr>
                <th>Канал</th>
                <th>Ящик</th>
                <th>Адрес для вебхука</th>
                <th>Состояние</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($drivers as $d)
                <tr>
                    <td><strong>{{ $d['title'] }}</strong><br><span class="text-help">код {{ $d['code'] }}</span></td>
                    <td>{{ $d['mailbox'] ? $d['mailbox']->name : '—' }}</td>
                    <td><code>{{ $d['url'] }}</code></td>
                    <td>
                        @if ($d['configured'])
                            <span class="text-success">подключён</span>
                        @else
                            <span class="text-danger">не настроен</span>
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
    <p class="text-help">
        Каждый канал настраивается в своём разделе — его добавляет модуль канала.
    </p>
@else
    <div class="alert alert-info">
        <p><strong>Каналов пока нет.</strong></p>
        <p>
            Система готова их принимать: есть общий адрес для вебхуков, приём сообщений
            в переписку, отметка канала в карточке диалога и отправка ответа обратно.
            Не хватает только драйвера нужного мессенджера — это отдельный модуль
            на несколько десятков строк.
        </p>
        <p class="no-margin">
            Как его написать — в документации проекта, файл <code>docs/channels.md</code>.
        </p>
    </div>
@endif
