<?php

namespace Modules\Channels\Http\Controllers;

use App\Conversation;
use App\Thread;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Channels\Contracts\StartsChats;
use Modules\Channels\Services\ChannelRegistry;
use Modules\Channels\Services\Intake;
use Modules\Channels\Services\Messenger;
use Modules\Channels\Services\Outgoing;

/**
 * Раздел «Мессенджеры» — переписка с клиентами из мессенджеров отдельно от почты.
 *
 * Сообщения хранятся там же, где и раньше, — в диалогах ядра: задачи, поиск,
 * помощник и почтовое окно диалога продолжают работать. Раздел — другой вид на них:
 * лента с пузырями, отправка сразу по Enter, без темы, копий и подписи.
 */
class MessengerController extends Controller
{
    /** Предел одного файла, КБ: Telegram не примет от бота больше 50 МБ, держим запас. */
    const MAX_FILE_KB = 20480;
    const MAX_FILES = 10;

    public function index(Request $request, $id = null)
    {
        $user = auth()->user();
        $open = $id ? $this->chatOrFail((int) $id) : null;
        if ($open) {
            // Вернулся в раздел — дальше ссылки на этот чат снова ведут сюда.
            session()->forget(Messenger::CARD_SESSION.$open->id);
        }

        return view('channels::messenger', [
            'openId'     => $open ? (int) $open->id : null,
            'hasChannel' => (bool) Messenger::mailboxIdsFor($user),
            'isAdmin'    => $user->isAdmin(),
        ]);
    }

    /**
     * Кнопка «Карточка»: почтовое окно диалога с назначением, историей клиента и задачами.
     * Отметка в сессии не даёт ссылкам на диалог уводить обратно в раздел, пока человек
     * работает в карточке; снимается, когда он снова открывает чат здесь.
     */
    public function card($id)
    {
        $conversation = $this->chatOrFail((int) $id);
        session([Messenger::CARD_SESSION.$conversation->id => 1]);

        return redirect()->away($conversation->url());
    }

    /**
     * Один опрос на всё: список чатов и новые сообщения открытого чата.
     * Страница зовёт его каждые несколько секунд.
     */
    public function poll(Request $request)
    {
        $user = auth()->user();
        $now = now();

        $chats = Messenger::chats($user);
        $last = Messenger::lastMessages($chats->pluck('id')->all());
        $data = [
            'now'      => $now->toDateTimeString(),
            'chats'    => $chats->map(function ($c) use ($last) {
                return Messenger::chatData($c, $last);
            })->values()->all(),
            'waiting'  => $chats->filter(function ($c) {
                return Messenger::isWaiting($c);
            })->count(),
            'accounts' => Messenger::accountsFor($user, $chats),
            'messages' => null,
        ];

        $openId = (int) $request->get('open');
        if ($openId) {
            $c = $this->chatOrNull($openId);
            if ($c) {
                $after = $request->has('after') ? (int) $request->get('after') : null;
                // Время сервера из прошлого опроса, а не браузера: часы у них расходятся.
                $since = $this->serverTime($request->get('since'));
                $data['chat'] = Messenger::chatData($c);
                $data['messages'] = Messenger::messages($c, $after, $since);
            }
        }

        return response()->json($data);
    }

    public function send(Request $request, $id)
    {
        $user = auth()->user();
        $conversation = $this->chatOrFail((int) $id);

        $request->validate([
            'text'    => 'nullable|string|max:4000',
            'files'   => 'nullable|array|max:'.self::MAX_FILES,
            'files.*' => 'file|max:'.self::MAX_FILE_KB,
        ], [
            'files.max'   => 'Не больше '.self::MAX_FILES.' файлов за раз.',
            'files.*.max' => 'Файл больше 20 МБ — мессенджер его не примет.',
            'text.max'    => 'Сообщение длиннее 4000 знаков — мессенджер его не примет.',
        ]);

        $text = preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', (string) $request->input('text', ''));
        $files = array_values(array_filter((array) $request->file('files', [])));
        if ($text === '' && !$files) {
            return response()->json(['ok' => false, 'error' => 'Нечего отправлять'], 422);
        }

        $driver = ChannelRegistry::byCode((int) $conversation->channel);
        if (!$driver) {
            return response()->json(['ok' => false, 'error' => 'Модуль мессенджера этого чата не установлен'], 422);
        }
        // Отвечает тот бот, которому клиент написал: у каждого бота свой ящик.
        $driver = Outgoing::driverFor(get_class($driver), $conversation);

        // Тем же путём, каким сообщение создаёт ядро: оно само ставит время ответа,
        // статус, папки и поднимает события (уведомления, задачи, помощник).
        // Ядро требует непустой текст — для одних файлов кладём невидимый символ,
        // отправка в мессенджер его отбрасывает.
        $thread = Thread::createExtended([
            'type'               => Thread::TYPE_MESSAGE,
            'body'               => $text !== '' ? nl2br(e($text)) : "\u{200B}",
            'created_by_user_id' => $user->id,
            'attachments'        => $files,
        ], $conversation);
        if (!$thread) {
            return response()->json(['ok' => false, 'error' => 'Сообщение не сохранилось'], 500);
        }

        // Ядро поставит отправку в очередь через 15 секунд (время на «Отменить» в почтовом
        // окне). В мессенджере отменять не принято — отправляем сразу; очередь потом
        // увидит отметку и второй раз не пошлёт.
        $result = Outgoing::deliver($driver, $conversation->fresh(), $thread);

        return response()->json([
            'ok'        => true,
            'delivered' => !empty($result['sent']),
            'error'     => $result['error'] ?? '',
            'messages'  => Messenger::messages($conversation, (int) $thread->id - 1),
        ]);
    }

    /**
     * «Написать» — первым, человеку, который ещё не писал: найти по @имени или номеру,
     * завести чат и отправить сообщение. Умеют не все подключения: бот Telegram не может
     * написать первым, личный аккаунт — может.
     */
    public function start(Request $request)
    {
        $user = auth()->user();
        $request->validate([
            'account_id' => 'required|integer',
            'to'         => 'required|string|max:191',
            'text'       => 'required|string|max:4000',
        ], [
            'to.required'   => 'Кому писать: @имя или номер телефона.',
            'text.required' => 'Напишите сообщение.',
        ]);
        $account = ChannelRegistry::account((int) $request->input('account_id'));
        if (!$account || !in_array((int) $account->mailbox_id, Messenger::mailboxIdsFor($user), true)) {
            abort(404);
        }
        $driver = ChannelRegistry::driverFor($account);
        if (!$driver instanceof StartsChats) {
            return response()->json(['ok' => false, 'error' => $account->name.' не может написать первым — так устроен мессенджер.'], 422);
        }
        if (!$account->active) {
            return response()->json(['ok' => false, 'error' => $account->name.' отключён.'], 422);
        }

        try {
            $person = $driver->findPerson((string) $request->input('to'));
        } catch (\RuntimeException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
        $customer = Intake::customerFor($driver::code(), $person['external_id'], $person['name']);
        if (!$customer) {
            return response()->json(['ok' => false, 'error' => 'Не удалось завести карточку клиента'], 500);
        }
        Intake::rememberContact((int) $account->mailbox_id, $customer, $person['external_id'],
            ['name' => $person['name'], 'username' => $person['username'] ?? '']);

        $text = trim((string) $request->input('text'));
        [$conversation, $thread] = Intake::outgoing($driver::code(), (int) $account->mailbox_id, $customer,
            nl2br(e($text)), (int) $user->id, 'Telegram: '.$person['name']);
        $result = Outgoing::deliver($driver, $conversation, $thread);

        return response()->json([
            'ok'        => true,
            'id'        => (int) $conversation->id,
            'delivered' => !empty($result['sent']),
            'error'     => $result['error'] ?? '',
        ]);
    }

    /** Закрыть чат или открыть снова — как кнопка статуса в почтовом окне. */
    public function status(Request $request, $id)
    {
        $user = auth()->user();
        $conversation = $this->chatOrFail((int) $id);
        $status = $request->input('status') === 'closed' ? Conversation::STATUS_CLOSED : Conversation::STATUS_ACTIVE;
        if (!$user->can('update', $conversation)) {
            abort(403);
        }
        if ((int) $conversation->status !== $status) {
            // Тем же методом, что кнопка статуса ядра: он пишет строку «закрыл» в историю,
            // двигает диалог по папкам и поднимает события.
            $conversation->changeStatus($status, $user);
        }

        return response()->json(['ok' => true, 'chat' => Messenger::chatData($conversation->fresh())]);
    }

    private function chatOrNull(int $id): ?Conversation
    {
        $c = Conversation::find($id);
        if (!$c || !(int) $c->channel || !ChannelRegistry::byCode((int) $c->channel)) {
            return null;
        }
        if ((int) $c->state !== Conversation::STATE_PUBLISHED || !auth()->user()->can('view', $c)) {
            return null;
        }

        return $c;
    }

    private function chatOrFail(int $id): Conversation
    {
        $c = $this->chatOrNull($id);
        if (!$c) {
            abort(404);
        }

        return $c;
    }

    private function serverTime($value): ?string
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $value)) {
            return null;
        }

        // Запас в несколько секунд: файл мог сохраниться прямо во время прошлого опроса.
        return \Carbon\Carbon::parse($value)->subSeconds(5)->toDateTimeString();
    }
}
