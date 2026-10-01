<?php

namespace Modules\Channels\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Channels\Services\ChannelRegistry;
use Modules\Channels\Services\Intake;

/**
 * Единственный вход для всех каналов: /channels/webhook/{key}.
 *
 * Отвечаем 200 всегда, когда запрос принят, — мессенджеры при любой другой
 * ошибке начинают слать повторы и в итоге отключают вебхук. Разбор ошибок идёт
 * в журнал приложения, а не в ответ отправителю.
 */
class WebhookController extends Controller
{
    public function handle(Request $request, string $key)
    {
        $driver = ChannelRegistry::find($key);
        if (!$driver) {
            // Ни одного драйвера с таким ключом: отвечаем 404 без подробностей —
            // перебирать ключи снаружи не должно быть удобно.
            abort(404);
        }

        if (!$driver->verify($request)) {
            \Log::warning('[channels] отклонён запрос к каналу '.$key.' с адреса '.$request->ip());
            abort(403);
        }

        try {
            $message = $driver->receive($request);
        } catch (\Throwable $e) {
            \Log::error('[channels] разбор запроса канала '.$key.': '.$e->getMessage());

            return response()->json(['ok' => true]);
        }

        // Служебное уведомление канала (отметки о прочтении, статусы) — сообщения нет.
        if (!$message) {
            return response()->json(['ok' => true]);
        }

        $mailboxId = (int) $driver->mailboxId();
        if (!$mailboxId) {
            \Log::error('[channels] канал '.$key.' не привязан к ящику — сообщение потеряно бы');

            return response()->json(['ok' => true]);
        }

        try {
            Intake::message($driver::code(), $mailboxId, $message);
        } catch (\Throwable $e) {
            \Log::error('[channels] приём сообщения канала '.$key.': '.$e->getMessage());
        }

        return response()->json(['ok' => true]);
    }
}
