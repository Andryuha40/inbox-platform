<?php

namespace Modules\Telegram\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Channels\Services\ChannelRegistry;
use Modules\Channels\Services\ChannelSettings;
use Modules\Telegram\Services\TelegramDriver;

/**
 * Настройки канала Telegram: токен бота, ящик для входящих и подключение вебхука.
 */
class TelegramController extends Controller
{
    public function save(Request $request)
    {
        $this->guard();

        $token = trim((string) $request->input('token', ''));
        if ($token !== '') {
            // Токен выглядит как «123456789:AA...». Проверяем до сохранения, иначе
            // канал будет молча не работать, а причина выяснится через неделю.
            if (!preg_match('/^\d{6,}:[A-Za-z0-9_\-]{20,}$/', $token)) {
                \Session::flash('flash_error_floating', 'Токен не похож на выданный BotFather. Ничего не сохранено.');

                return redirect()->route('settings', ['section' => 'telegram']);
            }
            ChannelSettings::setSecret(TelegramDriver::KEY, 'token', $token);
        }

        $mailboxId = (int) $request->input('mailbox_id', 0);
        if ($mailboxId && \App\Mailbox::find($mailboxId)) {
            ChannelSettings::set(TelegramDriver::KEY, 'mailbox_id', (string) $mailboxId);
        }

        \Session::flash('flash_success_floating', 'Настройки Telegram сохранены.');

        return redirect()->route('settings', ['section' => 'telegram']);
    }

    /** Сказать Telegram, куда слать сообщения. Секрет передаётся тем же вызовом. */
    public function connect()
    {
        $this->guard();

        $driver = new TelegramDriver();
        if (!$driver->isConfigured()) {
            \Session::flash('flash_error_floating', 'Сначала впишите токен и выберите ящик.');

            return redirect()->route('settings', ['section' => 'telegram']);
        }

        $result = $driver->call('setWebhook', [
            'url'             => ChannelRegistry::webhookUrl(TelegramDriver::KEY),
            'secret_token'    => ChannelSettings::webhookSecret(TelegramDriver::KEY),
            // Нас интересуют только сообщения: лишние обновления — лишняя нагрузка.
            'allowed_updates' => json_encode(['message']),
            // Старые необработанные обновления при переподключении не нужны:
            // иначе после паузы в переписку разом упадёт всё, что копилось.
            'drop_pending_updates' => 'true',
        ]);

        if ($result === null) {
            \Session::flash('flash_error_floating',
                'Telegram не принял адрес. Проверьте, что система открыта снаружи по https, и смотрите журнал.');
        } else {
            \Session::flash('flash_success_floating', 'Бот подключён: сообщения пойдут в выбранный ящик.');
        }

        return redirect()->route('settings', ['section' => 'telegram']);
    }

    public function disconnect()
    {
        $this->guard();

        (new TelegramDriver())->call('deleteWebhook', ['drop_pending_updates' => 'false']);
        \Session::flash('flash_success_floating', 'Бот отключён, сообщения в систему больше не идут.');

        return redirect()->route('settings', ['section' => 'telegram']);
    }

    private function guard(): void
    {
        if (!auth()->user() || !auth()->user()->isAdmin()) {
            abort(403);
        }
    }
}
