<?php

namespace Modules\Channels\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Channels\Services\ChannelRegistry;
use Modules\Channels\Services\Intake;

/**
 * Единственный вход для всех каналов: /channels/webhook/{key}.
 *
 * Код ответа решает судьбу сообщения: на 200 мессенджер считает его доставленным
 * и больше не присылает, на ошибку — держит у себя и повторяет. Поэтому:
 *   - 200 — принято, или это повтор, или служебное уведомление без сообщения,
 *     или запрос, который не разобрать никогда (повтор дал бы ту же ошибку);
 *   - 503/500 — принять не смогли сейчас, но сможем позже: канал не привязан
 *     к ящику или упала база. Мессенджер повторит, а в настройках канала будет видно,
 *     сколько сообщений ждут доставки. Ответь мы 200 — сообщение пропало бы навсегда.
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
            // Ошибка разбора повторится на каждом повторе того же запроса: держать его
            // у мессенджера бессмысленно. Пишем в журнал, чтобы починить разбор.
            \Log::error('[channels] разбор запроса канала '.$key.': '.$e->getMessage());

            return response()->json(['ok' => true]);
        }

        // Служебное уведомление канала (отметки о прочтении, статусы) — сообщения нет.
        if (!$message) {
            return response()->json(['ok' => true]);
        }

        $mailboxId = (int) $driver->mailboxId();
        if (!$mailboxId) {
            \Log::error('[channels] канал '.$key.' не привязан к ящику — сообщение оставлено мессенджеру до настройки');

            return response()->json(['ok' => false], 503);
        }

        try {
            Intake::message($driver::code(), $mailboxId, $message);
        } catch (\Throwable $e) {
            \Log::error('[channels] приём сообщения канала '.$key.': '.$e->getMessage());

            return response()->json(['ok' => false], 500);
        }

        return response()->json(['ok' => true]);
    }
}
