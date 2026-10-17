<?php

namespace Modules\Broadcasts\Http\Controllers;

use App\Mailbox;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Modules\Broadcasts\Mail\BroadcastMail;
use Modules\Broadcasts\Services\Placeholders;
use Modules\Broadcasts\Services\Sender;
use Modules\Channels\Services\ChannelRegistry;

/**
 * Рассылки: черновик → проверка (кому уйдёт, пробное письмо себе) → запуск → ход отправки.
 */
class BroadcastsController extends Controller
{
    const STATUSES = [
        'draft'   => 'черновик',
        'running' => 'идёт',
        'paused'  => 'остановлена',
        'done'    => 'завершена',
    ];

    public function index()
    {
        $this->guard();
        $broadcasts = DB::table('broadcasts as b')
            ->leftJoin('broadcast_lists as l', 'l.id', '=', 'b.list_id')
            ->select('b.*', 'l.name as list_name')
            ->orderBy('b.id', 'desc')->limit(200)->get();
        $progress = [];
        foreach ($broadcasts as $b) {
            $progress[$b->id] = Sender::progress((int) $b->id);
        }

        return view('broadcasts::index', [
            'broadcasts' => $broadcasts,
            'progress'   => $progress,
            'statuses'   => self::STATUSES,
            'hasLists'   => DB::table('broadcast_lists')->exists(),
        ]);
    }

    public function create(Request $request)
    {
        $this->guard();

        return $this->form((object) [
            'id'                 => null,
            'name'               => '',
            'list_id'            => (int) $request->get('list_id') ?: null,
            'send_email'         => true,
            'mailbox_id'         => null,
            'subject'            => '',
            'email_body'         => "Здравствуйте, {имя}!\n\n",
            'send_telegram'      => false,
            'account_id'         => null,
            'telegram_body'      => "Здравствуйте, {имя}!\n\n",
            'telegram_stop_hint' => true,
            'email_rate'         => 10,
            'status'             => 'draft',
        ]);
    }

    public function edit($id)
    {
        $b = $this->findOrFail((int) $id);
        if ($b->status !== 'draft') {
            return redirect()->route('broadcasts.show', ['id' => $b->id]);
        }

        return $this->form($b);
    }

    public function store(Request $request)
    {
        $this->guard();
        $data = $this->validated($request);
        $id = DB::table('broadcasts')->insertGetId($data + [
            'status'     => 'draft',
            'created_by' => auth()->id(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return redirect()->route('broadcasts.show', ['id' => $id]);
    }

    public function update(Request $request, $id)
    {
        $b = $this->findOrFail((int) $id);
        if ($b->status !== 'draft') {
            \Session::flash('flash_error_floating', 'Запущенную рассылку менять нельзя: часть уже ушла.');

            return redirect()->route('broadcasts.show', ['id' => $b->id]);
        }
        DB::table('broadcasts')->where('id', $b->id)->update($this->validated($request) + ['updated_at' => now()]);

        return redirect()->route('broadcasts.show', ['id' => $b->id]);
    }

    public function show($id)
    {
        $b = $this->findOrFail((int) $id);
        $data = [
            'b'        => $b,
            'statuses' => self::STATUSES,
            'list'     => DB::table('broadcast_lists')->where('id', $b->list_id)->first(),
            'mailbox'  => $b->mailbox_id ? Mailbox::find($b->mailbox_id) : null,
            'account'  => $b->account_id ? ChannelRegistry::account((int) $b->account_id) : null,
        ];
        if ($b->status === 'draft') {
            $data['summary'] = Sender::summary(Sender::plan($b));
            // Предпросмотр на живом получателе: как увидит текст первый человек из списка.
            $sample = DB::table('broadcast_contacts')->where('list_id', $b->list_id)
                ->orderByRaw('name IS NULL')->orderBy('id')->first();
            $vars = Placeholders::forContact($sample, $data['account']);
            $data['sample'] = $sample;
            $data['previewSubject'] = Placeholders::apply((string) $b->subject, $vars, false);
            $data['previewEmail'] = Placeholders::apply((string) $b->email_body, $vars, false);
            $data['previewTelegram'] = Placeholders::apply((string) $b->telegram_body, $vars, false);
        } else {
            $data['progress'] = Sender::progress((int) $b->id);
            $data['problems'] = $this->problems((int) $b->id);
        }

        return view('broadcasts::show', $data);
    }

    /** Пробное письмо себе — посмотреть, как выглядит, до отправки людям. */
    public function test($id)
    {
        $b = $this->findOrFail((int) $id);
        $user = auth()->user();
        $mailbox = Mailbox::find($b->mailbox_id);
        if (!$b->send_email || !$mailbox) {
            return $this->back($b, false, 'В рассылке нет письма или не выбран ящик отправителя.');
        }
        $vars = ['name' => (string) $user->first_name, 'botLink' => ''];
        try {
            \MailHelper::setMailDriver($mailbox);
            \Mail::to([['name' => $user->getFullName(), 'email' => $user->email]])->send(new BroadcastMail(
                $mailbox,
                '[Проба] '.Placeholders::apply((string) $b->subject, $vars, false),
                Placeholders::apply((string) $b->email_body, $vars, false),
                route('broadcasts.show', ['id' => $b->id])
            ));
        } catch (\Throwable $e) {
            return $this->back($b, false, 'Письмо не ушло: '.mb_substr($e->getMessage(), 0, 300));
        }

        return $this->back($b, true, 'Пробное письмо отправлено на '.$user->email.'.');
    }

    public function start($id)
    {
        $b = $this->findOrFail((int) $id);
        if (!in_array($b->status, ['draft', 'paused'], true)) {
            return $this->back($b, false, 'Рассылка уже идёт или завершена.');
        }
        $problem = $this->cannotStart($b);
        if ($problem) {
            return $this->back($b, false, $problem);
        }
        Sender::start($b);

        return $this->back($b, true, 'Рассылка запущена: первые сообщения уйдут в течение минуты.');
    }

    public function pause($id)
    {
        $b = $this->findOrFail((int) $id);
        if ($b->status === 'running') {
            DB::table('broadcasts')->where('id', $b->id)->update(['status' => 'paused', 'updated_at' => now()]);
        }

        return $this->back($b, true, 'Рассылка остановлена. Продолжить можно в любой момент — уже отправленным повторно не уйдёт.');
    }

    public function destroy($id)
    {
        $b = $this->findOrFail((int) $id);
        if ($b->status === 'running') {
            return $this->back($b, false, 'Сначала остановите рассылку.');
        }
        DB::table('broadcast_deliveries')->where('broadcast_id', $b->id)->delete();
        DB::table('broadcasts')->where('id', $b->id)->delete();
        \Session::flash('flash_success_floating', 'Рассылка удалена.');

        return redirect()->route('broadcasts.index');
    }

    /** Ход отправки — для страницы рассылки, обновляется сам. */
    public function progress($id)
    {
        $b = $this->findOrFail((int) $id);

        return response()->json([
            'status'   => $b->status,
            'label'    => self::STATUSES[$b->status] ?? $b->status,
            'progress' => Sender::progress((int) $b->id),
        ]);
    }

    private function problems(int $id)
    {
        return DB::table('broadcast_deliveries')->where('broadcast_id', $id)
            ->whereIn('status', ['failed', 'skipped'])->orderBy('status')->orderBy('id')->limit(300)->get();
    }

    private function cannotStart($b): string
    {
        if ($b->send_email && !Mailbox::find($b->mailbox_id)) {
            return 'Не выбран ящик, с которого уходят письма.';
        }
        if ($b->send_telegram) {
            $account = ChannelRegistry::account((int) $b->account_id);
            if (!$account || !$account->active) {
                return 'Бот для Telegram не выбран или отключён.';
            }
        }
        $summary = Sender::summary(Sender::plan($b));
        $total = ($summary['email']['ok'] ?? 0) + ($summary['telegram']['ok'] ?? 0);

        return $total ? '' : 'Некому отправлять: в списке нет ни одного доступного получателя.';
    }

    private function validated(Request $request): array
    {
        $request->validate([
            'name'          => 'required|string|max:191',
            'list_id'       => 'required|integer|exists:broadcast_lists,id',
            'mailbox_id'    => 'nullable|integer|exists:mailboxes,id',
            'account_id'    => 'nullable|integer|exists:channel_accounts,id',
            'subject'       => 'nullable|string|max:255',
            'email_body'    => 'nullable|string|max:20000',
            'telegram_body' => 'nullable|string|max:3800',
            'email_rate'    => 'nullable|integer|min:1|max:120',
        ], [
            'telegram_body.max' => 'Сообщение в Telegram — не длиннее 3800 знаков (предел Telegram 4096 вместе с подписью).',
        ]);
        $email = (bool) $request->input('send_email');
        $tg = (bool) $request->input('send_telegram');
        $errors = [];
        if (!$email && !$tg) {
            $errors['send_email'] = 'Выберите, куда отправлять: почта, Telegram или оба.';
        }
        if ($email && (!$request->input('mailbox_id') || trim((string) $request->input('subject')) === ''
            || trim((string) $request->input('email_body')) === '')) {
            $errors['subject'] = 'Для письма нужны ящик отправителя, тема и текст.';
        }
        if ($tg && (!$request->input('account_id') || trim((string) $request->input('telegram_body')) === '')) {
            $errors['telegram_body'] = 'Для Telegram нужны бот и текст сообщения.';
        }
        if ($errors) {
            throw \Illuminate\Validation\ValidationException::withMessages($errors);
        }

        return [
            'name'               => trim((string) $request->input('name')),
            'list_id'            => (int) $request->input('list_id'),
            'send_email'         => $email,
            'mailbox_id'         => (int) $request->input('mailbox_id') ?: null,
            'subject'            => trim((string) $request->input('subject')) ?: null,
            'email_body'         => (string) $request->input('email_body') ?: null,
            'send_telegram'      => $tg,
            'account_id'         => (int) $request->input('account_id') ?: null,
            'telegram_body'      => (string) $request->input('telegram_body') ?: null,
            'telegram_stop_hint' => (bool) $request->input('telegram_stop_hint'),
            'email_rate'         => (int) $request->input('email_rate') ?: 10,
        ];
    }

    private function form($b)
    {
        $this->guard();
        $mailboxIds = ChannelRegistry::channelMailboxIds();

        return view('broadcasts::form', [
            'b'         => $b,
            'lists'     => DB::table('broadcast_lists')->orderBy('name')->get(),
            // Письма — только из почтовых ящиков, не из служебных ящиков ботов.
            'mailboxes' => Mailbox::whereNotIn('id', $mailboxIds ?: [0])->orderBy('name')->get(),
            'accounts'  => array_values(array_filter(ChannelRegistry::accounts(), function ($a) {
                return $a->active;
            })),
        ]);
    }

    private function back($b, bool $ok, string $message)
    {
        \Session::flash($ok ? 'flash_success_floating' : 'flash_error_floating', $message);

        return redirect()->route('broadcasts.show', ['id' => $b->id]);
    }

    private function findOrFail(int $id)
    {
        $this->guard();
        $b = DB::table('broadcasts')->where('id', $id)->first();
        if (!$b) {
            abort(404);
        }

        return $b;
    }

    /** Рассылка от имени компании — решение администратора. */
    private function guard(): void
    {
        if (!auth()->user() || !auth()->user()->isAdmin()) {
            abort(403);
        }
    }
}
