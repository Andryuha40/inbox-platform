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
    public function handle(Request $request, string $key, $account = null)
    {
        // Подключение — из адреса. Старый адрес без номера (до появления нескольких
        // ботов) ведёт на первое подключение драйвера: бот, настроенный тогда, работает дальше.
        $acc = null;
        foreach (ChannelRegistry::accounts() as $a) {
            if ($a->driver === $key && ($account === null || (int) $a->id === (int) $account)) {
                $acc = $a;
                break;
            }
        }
        $driver = $acc ? ChannelRegistry::driverFor($acc) : null;
        if (!$driver) {
            // Ни драйвера, ни подключения: отвечаем 404 без подробностей —
            // перебирать адреса снаружи не должно быть удобно.
            abort(404);
        }

        if (!$driver->verify($request)) {
            \Log::warning('[channels] отклонён запрос к каналу '.$key.'/'.$acc->id.' с адреса '.$request->ip());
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

        $mailboxId = (int) $acc->mailbox_id;
        if (!$mailboxId) {
            \Log::error('[channels] у подключения '.$key.'/'.$acc->id.' нет ящика — сообщение оставлено мессенджеру до настройки');

            return response()->json(['ok' => false], 503);
        }

        // Номера сообщений у разных ботов совпадают: у каждого бота свой счёт. Без номера
        // подключения второе «сообщение №42» считалось бы повтором первого и пропадало.
        if ((string) ($message['external_message_id'] ?? '') !== '') {
            $message['external_message_id'] = $acc->id.':'.$message['external_message_id'];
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
