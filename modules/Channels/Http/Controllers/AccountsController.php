<?php

namespace Modules\Channels\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Channels\Contracts\NeedsInput;
use Modules\Channels\Services\Accounts;
use Modules\Channels\Services\ChannelRegistry;

/**
 * Боты и другие подключения: добавить, отключить, подключить снова.
 *
 * Добавляет только администратор: подключение заводит служебный ящик и решает,
 * кому из сотрудников он виден. Ответы — JSON для окна в разделе «Мессенджеры»;
 * кнопки в «Настройки → Каналы» шлют обычную форму и получают переход обратно.
 */
class AccountsController extends Controller
{
    /** Что можно подключить: мессенджеры и поля их формы. */
    public function drivers()
    {
        $this->guard();
        $out = [];
        foreach (ChannelRegistry::all() as $key => $driver) {
            $out[] = [
                'key'     => $key,
                'title'   => $driver::title(),
                'noun'    => $driver::accountNoun(),
                'fields'  => $driver::accountFields(),
                // Необязательное у драйвера: пояснение над формой и «чаты видят только вы»
                // по умолчанию — для личного аккаунта это разумнее, чем открыть всем.
                'intro'   => method_exists($driver, 'accountIntro') ? $driver::accountIntro() : '',
                'private' => method_exists($driver, 'privateByDefault') && $driver::privateByDefault(),
            ];
        }

        return response()->json(['drivers' => $out]);
    }

    public function store(Request $request)
    {
        $this->guard();
        $driverKey = (string) $request->input('driver');
        $input = (array) $request->input('fields', []);

        try {
            $account = Accounts::create($driverKey, $input, (bool) $request->input('for_all'), auth()->user());
        } catch (NeedsInput $e) {
            // Следующий шаг входа (код из Telegram, пароль): окно спросит ещё поля.
            return response()->json(['ok' => false, 'step' => true, 'message' => $e->getMessage(),
                                     'fields' => $e->fields, 'keep' => $e->keep]);
        } catch (\RuntimeException $e) {
            return $this->answer($request, false, $e->getMessage());
        }

        return $this->answer($request, true, $account->name.' подключён — новые сообщения появятся в разделе «Мессенджеры».', [
            'account' => ['id' => (int) $account->id, 'name' => (string) $account->name],
        ]);
    }

    public function disable(Request $request, $id)
    {
        $this->guard();
        $account = $this->accountOrFail((int) $id);
        try {
            Accounts::disable($account);
        } catch (\Throwable $e) {
            return $this->answer($request, false, 'Не удалось отключить: '.$e->getMessage());
        }

        return $this->answer($request, true, $account->name.' отключён: сообщения в систему больше не идут, переписка осталась.');
    }

    public function enable(Request $request, $id)
    {
        $this->guard();
        $account = $this->accountOrFail((int) $id);
        try {
            Accounts::enable($account);
        } catch (\RuntimeException $e) {
            return $this->answer($request, false, $e->getMessage());
        }

        return $this->answer($request, true, $account->name.' подключён.');
    }

    private function accountOrFail(int $id)
    {
        $account = ChannelRegistry::account($id);
        if (!$account) {
            abort(404);
        }

        return $account;
    }

    private function answer(Request $request, bool $ok, string $message, array $extra = [])
    {
        if ($request->expectsJson()) {
            return response()->json(['ok' => $ok, 'message' => $message] + $extra, $ok ? 200 : 422);
        }
        \Session::flash($ok ? 'flash_success_floating' : 'flash_error_floating', $message);

        return redirect()->route('settings', ['section' => 'channels']);
    }

    private function guard(): void
    {
        if (!auth()->user() || !auth()->user()->isAdmin()) {
            abort(403);
        }
    }
}
