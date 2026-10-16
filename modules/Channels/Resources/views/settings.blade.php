@php
    use Modules\Channels\Services\ChannelRegistry;

    $drivers = ChannelRegistry::all();
    $rows = [];
    foreach (ChannelRegistry::accounts() as $a) {
        $driver = ChannelRegistry::driverFor($a);
        try {
            // Состояние спрашиваем у самого мессенджера: запись в базе могла разойтись с ним.
            $status = $driver ? $driver->status() : ['ok' => false, 'text' => 'модуль не установлен', 'details' => []];
        } catch (\Throwable $e) {
            \Log::error('[channels] состояние подключения '.$a->id.': '.$e->getMessage());
            $status = ['ok' => false, 'text' => 'не удалось проверить', 'details' => []];
        }
        $rows[] = [
            'account' => $a,
            'title'   => $driver ? $driver::title() : $a->driver,
            'status'  => $status,
            'mailbox' => $a->mailbox,
            'users'   => $a->mailbox ? $a->mailbox->users()->count() : 0,
        ];
    }
@endphp

<p>
    Почта настраивается в разделе «Ящики». Здесь — мессенджеры: боты и другие подключения.
    Переписка с ними идёт в разделе <a href="{{ route('channels.messenger') }}">«Мессенджеры»</a>.
</p>

@if (!count($drivers))
    <div class="alert alert-info">
        <p><strong>Ни один мессенджер не установлен.</strong></p>
        <p class="no-margin">
            Система готова их принимать: нужен модуль-драйвер мессенджера. Как его написать —
            в документации проекта, файл <code>docs/channels.md</code>.
        </p>
    </div>
@else
    <p>
        <a href="{{ route('channels.messenger', ['add' => 1]) }}" class="btn btn-primary">+ Добавить бота</a>
        <span class="text-help">&nbsp; Установлено: {{ implode(', ', array_map(function ($d) { return $d::title(); }, $drivers)) }}</span>
    </p>

    @if (count($rows))
        <table class="table">
            <thead>
                <tr>
                    <th>Подключение</th>
                    <th>Состояние</th>
                    <th>Кто видит</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $r)
                    @php($a = $r['account'])
                    <tr>
                        <td>
                            <strong>{{ $a->name }}</strong><br>
                            <span class="text-help">{{ $r['title'] }}</span>
                        </td>
                        <td>
                            @if (!$a->active)
                                <span class="text-help">отключён вручную</span>
                            @elseif ($r['status']['ok'])
                                <span class="text-success">{{ $r['status']['text'] }}</span>
                            @else
                                <span class="text-danger">{{ $r['status']['text'] }}</span>
                            @endif
                            @foreach ($r['status']['details'] ?? [] as $label => $value)
                                <br><span class="text-help">{{ $label }}: {{ $value }}</span>
                            @endforeach
                        </td>
                        <td>
                            @if ($r['mailbox'])
                                {{ $r['users'] }} сотр. и администраторы<br>
                                <a href="{{ route('mailboxes.permissions', ['id' => $r['mailbox']->id]) }}" class="text-help">изменить доступ</a>
                            @else
                                —
                            @endif
                        </td>
                        <td class="text-right" style="white-space: nowrap">
                            @if (!$a->active || !$r['status']['ok'])
                                <form method="POST" action="{{ route('channels.accounts.enable', ['id' => $a->id]) }}" style="display:inline">
                                    {{ csrf_field() }}
                                    <button type="submit" class="btn btn-default btn-sm">Подключить</button>
                                </form>
                            @endif
                            @if ($a->active)
                                <form method="POST" action="{{ route('channels.accounts.disable', ['id' => $a->id]) }}" style="display:inline">
                                    {{ csrf_field() }}
                                    <button type="submit" class="btn btn-link btn-sm" style="color:#b94a48">Отключить</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <p class="text-help">
            «Подключить» заново сообщает мессенджеру адрес системы — нажмите, если сменился адрес
            или бот получает сообщения в другой системе. «Отключить» останавливает приём,
            переписка остаётся на месте.
        </p>
    @else
        <div class="alert alert-info">Ботов пока нет — добавьте первого кнопкой выше.</div>
    @endif

    <div class="alert alert-info">
        <strong>Что бот видит.</strong> Только то, что написали ему самому: переписку вашего личного
        аккаунта обычный бот не получает. Чтобы в систему попадали сообщения, адресованные вашему
        номеру, бота подключают к аккаунту в разделе «Telegram для бизнеса» — этот режим пока не поддержан.
    </div>
@endif
