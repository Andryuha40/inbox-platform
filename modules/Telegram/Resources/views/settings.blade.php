@php
    use Modules\Channels\Services\ChannelRegistry;
    use Modules\Channels\Services\ChannelSettings;
    use Modules\Telegram\Services\TelegramDriver;

    $driver = new TelegramDriver();
    $hasToken = ChannelSettings::hasSecret(TelegramDriver::KEY, 'token');
    $mailboxId = (int) ChannelSettings::get(TelegramDriver::KEY, 'mailbox_id', '0');
    $mailboxes = \App\Mailbox::orderBy('name')->get();
    $url = ChannelRegistry::webhookUrl(TelegramDriver::KEY);

    // Состояние подключения спрашиваем у самого Telegram: наша запись в базе могла
    // разойтись с тем, что у него на самом деле.
    $info = $hasToken ? $driver->call('getWebhookInfo') : null;
    $live = (string) ($info['result']['url'] ?? '');
    $lastError = (string) ($info['result']['last_error_message'] ?? '');
    $pending = (int) ($info['result']['pending_update_count'] ?? 0);
    $me = $hasToken ? $driver->call('getMe') : null;
    $botName = (string) ($me['result']['username'] ?? '');
@endphp

<p>
    Клиенты пишут боту в Telegram, их сообщения попадают в выбранный ящик обычными диалогами,
    а ответ сотрудника уходит обратно в чат.
</p>

@if ($hasToken)
    <table class="table">
        <tbody>
            <tr>
                <th style="width: 220px">Бот</th>
                <td>{{ $botName !== '' ? '@'.$botName : 'токен сохранён, но Telegram не отвечает' }}</td>
            </tr>
            <tr>
                <th>Состояние</th>
                <td>
                    @if ($live !== '' && $live === $url)
                        <span class="text-success">подключён</span>
                    @elseif ($live !== '')
                        <span class="text-danger">подключён к другому адресу:</span> <code>{{ $live }}</code>
                    @else
                        <span class="text-danger">не подключён</span> — сообщения в систему не идут
                    @endif
                </td>
            </tr>
            @if ($lastError !== '')
                <tr>
                    <th>Последняя ошибка</th>
                    <td class="text-danger">{{ $lastError }}</td>
                </tr>
            @endif
            @if ($pending > 0)
                <tr>
                    <th>Ждут доставки</th>
                    <td>{{ $pending }} — Telegram не смог их отдать</td>
                </tr>
            @endif
            <tr>
                <th>Адрес для Telegram</th>
                <td><code>{{ $url }}</code></td>
            </tr>
        </tbody>
    </table>
@endif

<form method="POST" action="{{ route('telegram.settings.save') }}" class="form-horizontal">
    {{ csrf_field() }}

    <div class="form-group">
        <label class="col-sm-3 control-label">Токен бота</label>
        <div class="col-sm-6">
            <input type="password" class="form-control" name="token" autocomplete="new-password"
                   placeholder="{{ $hasToken ? 'сохранён — впишите новый, чтобы заменить' : '123456789:AA...' }}">
            <p class="help-block">
                Выдаёт @BotFather в Telegram: команда <code>/newbot</code>, затем <code>/token</code>.
                Хранится в зашифрованном виде и обратно не показывается.
            </p>
        </div>
    </div>

    <div class="form-group">
        <label class="col-sm-3 control-label">Ящик для сообщений</label>
        <div class="col-sm-6">
            <select name="mailbox_id" class="form-control">
                <option value="0">— выберите —</option>
                @foreach ($mailboxes as $m)
                    <option value="{{ $m->id }}" @if ($m->id == $mailboxId) selected @endif>{{ $m->name }} ({{ $m->email }})</option>
                @endforeach
            </select>
            <p class="help-block">Сюда будут складываться диалоги из Telegram.</p>
        </div>
    </div>

    <div class="form-group">
        <div class="col-sm-6 col-sm-offset-3">
            <button type="submit" class="btn btn-primary">Сохранить</button>
        </div>
    </div>
</form>

{{-- Отдельными формами: вложенные формы в HTML недопустимы. --}}
<form method="POST" action="{{ route('telegram.connect') }}" class="form-horizontal">
    {{ csrf_field() }}
    <div class="form-group">
        <div class="col-sm-6 col-sm-offset-3">
            <button type="submit" class="btn btn-bordered" @if (!$driver->isConfigured()) disabled @endif>
                Подключить бота
            </button>
            <p class="help-block">
                Скажет Telegram, куда слать сообщения. Нужно нажать один раз после сохранения токена
                и при смене адреса системы.
            </p>
        </div>
    </div>
</form>

@if ($live !== '')
    <form method="POST" action="{{ route('telegram.disconnect') }}" class="form-horizontal">
        {{ csrf_field() }}
        <div class="form-group">
            <div class="col-sm-6 col-sm-offset-3">
                <button type="submit" class="btn btn-link" style="padding-left: 0; color: #b94a48;">Отключить бота</button>
                <p class="help-block">Сообщения перестанут приходить в систему. Переписка останется на месте.</p>
            </div>
        </div>
    </form>
@endif

<div class="alert alert-info">
    <strong>Что бот видит.</strong> Только то, что написали ему самому: переписку вашего личного
    аккаунта обычный бот не получает. Чтобы в систему попадали сообщения, адресованные вашему
    номеру, бота подключают к аккаунту в разделе «Telegram для бизнеса» — это другой режим,
    и он пока не поддержан.
</div>
