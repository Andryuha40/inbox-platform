<?php

namespace Modules\Broadcasts\Http\Controllers;

use App\Mailbox;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Modules\Broadcasts\Mail\BroadcastMail;
use Modules\Broadcasts\Services\EmailContent;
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

    /** Вложения письма: столько файлов и такого размера почта получателей принимает без проблем. */
    const MAX_FILES = 5;
    const MAX_FILE_KB = 10240;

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
            'email_body'         => '<p>Здравствуйте, {имя}!</p><p><br></p>',
            'email_format'       => EmailContent::FORMAT_HTML,
            'email_files'        => null,
            'send_telegram'      => false,
            'account_id'         => null,
            'telegram_body'      => "Здравствуйте, {имя}!\n\n",
            'telegram_stop_hint' => true,
            'telegram_image'     => null,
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
        $data = $this->validated($request) + $this->imageFields($request, null) + $this->emailFiles($request, null);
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
        DB::table('broadcasts')->where('id', $b->id)->update($this->validated($request) + $this->imageFields($request, $b)
            + $this->emailFiles($request, $b) + ['updated_at' => now()]);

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
            // Письмо целиком, как в почте получателя, — показывается в отдельной рамке:
            // стили письма не должны смешиваться со стилями страницы.
            $sender = $data['mailbox'] ? (string) ($data['mailbox']->getMailFrom()['name'] ?? $data['mailbox']->name) : '';
            $data['previewEmail'] = EmailContent::document((string) ($b->email_format ?: EmailContent::FORMAT_TEXT),
                Sender::emailBody($b, $vars), $sample ? Placeholders::unsubscribeUrl($sample) : '#', $sender);
            $data['emailFiles'] = EmailContent::files($b);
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
                Sender::emailBody($b, $vars),
                route('broadcasts.show', ['id' => $b->id]),
                (string) ($b->email_format ?: EmailContent::FORMAT_TEXT),
                EmailContent::files($b)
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

    /** Картинка рассылки — для предпросмотра на странице рассылки. */
    public function image($id)
    {
        $b = $this->findOrFail((int) $id);
        $full = $b->telegram_image ? storage_path('app/'.$b->telegram_image) : '';
        if ($full === '' || !is_file($full)) {
            abort(404);
        }

        return response()->file($full, ['Content-Type' => $b->telegram_image_mime ?: 'image/jpeg',
                                        'Cache-Control' => 'private, max-age=3600']);
    }

    /**
     * Картинка из формы: новая заменяет прежнюю, «убрать» — удаляет. Файл кладём вне
     * публичной папки: до запуска рассылка — черновик, и картинку видят только сотрудники.
     */
    private function imageFields(Request $request, $b): array
    {
        $old = $b ? (string) $b->telegram_image : '';
        $drop = function () use ($old) {
            if ($old !== '' && is_file(storage_path('app/'.$old))) {
                @unlink(storage_path('app/'.$old));
            }
        };
        if ($request->hasFile('telegram_image')) {
            $file = $request->file('telegram_image');
            $ext = strtolower($file->getClientOriginalExtension() ?: 'jpg');
            $path = 'broadcasts/'.bin2hex(random_bytes(10)).'.'.preg_replace('/[^a-z0-9]/', '', $ext);
            $dir = storage_path('app/broadcasts');
            if (!is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
            $file->move($dir, basename($path));
            $drop();

            return [
                'telegram_image'      => $path,
                'telegram_image_name' => mb_substr($file->getClientOriginalName() ?: basename($path), 0, 191),
                'telegram_image_mime' => $file->getClientMimeType() ?: 'image/jpeg',
            ];
        }
        if ($request->input('telegram_image_remove')) {
            $drop();

            return ['telegram_image' => null, 'telegram_image_name' => null, 'telegram_image_mime' => null];
        }

        return [];
    }

    /**
     * Картинка, вставленная в редактор письма: сохраняется сразу и встаёт в письмо ссылкой.
     * Ответ — адрес картинки для редактора.
     */
    public function uploadImage(Request $request)
    {
        $this->guard();
        $file = $request->file('image');
        if (!$file || !$file->isValid()) {
            return response()->json(['ok' => false, 'error' => 'Файл не загрузился'], 422);
        }
        $ext = strtolower($file->getClientOriginalExtension() ?: '');
        $mimeExt = array_search((string) $file->getMimeType(), EmailContent::IMAGE_TYPES, true);
        try {
            $url = EmailContent::storeImage((string) file_get_contents($file->getRealPath()),
                isset(EmailContent::IMAGE_TYPES[$ext]) ? $ext : (string) $mimeExt);
        } catch (\RuntimeException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true, 'url' => $url]);
    }

    /** Вложение письма — посмотреть, что приложено, до отправки. */
    public function file($id, $n)
    {
        $b = $this->findOrFail((int) $id);
        $files = EmailContent::files($b);
        $f = $files[(int) $n] ?? null;
        if (!$f) {
            abort(404);
        }

        return response()->download(storage_path('app/'.$f['path']), $f['name']);
    }

    /**
     * Вложения письма: новые добавляются к прежним, отмеченные «убрать» удаляются.
     * Файлы лежат вне публичной папки: их видят только сотрудники и получатели письма.
     */
    private function emailFiles(Request $request, $b): array
    {
        $files = $b ? EmailContent::files($b) : [];
        $remove = array_map('intval', (array) $request->input('email_files_remove', []));
        $kept = [];
        foreach ($files as $i => $f) {
            if (in_array($i, $remove, true)) {
                @unlink(storage_path('app/'.$f['path']));
                continue;
            }
            $kept[] = $f;
        }
        $dir = storage_path('app/broadcasts/files');
        foreach ((array) $request->file('email_files', []) as $file) {
            if (!$file || !$file->isValid()) {
                continue;
            }
            if (!is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
            $name = mb_substr($file->getClientOriginalName() ?: 'file', 0, 150);
            $stored = bin2hex(random_bytes(10)).'.'.(preg_replace('/[^a-z0-9]/', '', strtolower($file->getClientOriginalExtension())) ?: 'bin');
            $size = (int) $file->getSize();
            $mime = (string) ($file->getClientMimeType() ?: 'application/octet-stream');
            $file->move($dir, $stored);
            $kept[] = ['path' => 'broadcasts/files/'.$stored, 'name' => $name, 'mime' => $mime, 'size' => $size];
        }
        if (!$b && !$kept) {
            return [];
        }

        return ['email_files' => $kept ? json_encode($kept, JSON_UNESCAPED_UNICODE) : null];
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
                return 'Бот или аккаунт Telegram не выбран или отключён.';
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
            'email_body'    => 'nullable|string|max:2000000',
            'email_raw'     => 'nullable|string|max:2000000',
            'email_files'   => 'nullable|array|max:'.self::MAX_FILES,
            'email_files.*' => 'file|max:'.self::MAX_FILE_KB,
            'telegram_body' => 'nullable|string|max:3800',
            'telegram_image' => 'nullable|file|mimes:jpeg,jpg,png,webp,gif|max:10240',
            'email_rate'    => 'nullable|integer|min:1|max:120',
        ], [
            'telegram_body.max'    => 'Сообщение в Telegram — не длиннее 3800 знаков (предел Telegram 4096 вместе с подписью).',
            'telegram_image.mimes' => 'Картинка — JPG, PNG, WEBP или GIF.',
            'telegram_image.max'   => 'Картинка больше 10 МБ — Telegram не примет её как фото.',
            'email_files.max'      => 'К письму — не больше '.self::MAX_FILES.' файлов.',
            'email_files.*.max'    => 'Файл больше 10 МБ — тяжёлые вложения почта получателей часто не принимает.',
            'email_body.max'       => 'Письмо слишком большое. Картинки вставляйте кнопкой «Картинка», а не текстом.',
        ]);
        $email = (bool) $request->input('send_email');
        $tg = (bool) $request->input('send_telegram');
        $format = $request->input('email_format') === EmailContent::FORMAT_RAW ? EmailContent::FORMAT_RAW : EmailContent::FORMAT_HTML;
        $body = (string) $request->input($format === EmailContent::FORMAT_RAW ? 'email_raw' : 'email_body', '');
        $body = EmailContent::inlineDataImages(EmailContent::clean($body));
        // Пустой редактор оставляет <p><br></p> — это не текст письма.
        $bodyEmpty = trim(html_entity_decode(strip_tags($body), ENT_QUOTES, 'UTF-8')) === '' && stripos($body, '<img') === false;
        $errors = [];
        if (!$email && !$tg) {
            $errors['send_email'] = 'Выберите, куда отправлять: почта, Telegram или оба.';
        }
        if ($email && (!$request->input('mailbox_id') || trim((string) $request->input('subject')) === '' || $bodyEmpty)) {
            $errors['subject'] = 'Для письма нужны ящик отправителя, тема и текст.';
        }
        $hasImage = $request->hasFile('telegram_image')
            || (!$request->input('telegram_image_remove') && $request->route('id')
                && DB::table('broadcasts')->where('id', (int) $request->route('id'))->value('telegram_image'));
        if ($tg && (!$request->input('account_id') || (trim((string) $request->input('telegram_body')) === '' && !$hasImage))) {
            $errors['telegram_body'] = 'Для Telegram нужны бот или аккаунт и текст сообщения или картинка.';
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
            'email_body'         => $bodyEmpty ? null : $body,
            'email_format'       => $format,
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
        // Прежние письма простым текстом открываются уже в редакторе — с теми же абзацами и ссылками.
        if (($b->email_format ?? EmailContent::FORMAT_TEXT) === EmailContent::FORMAT_TEXT) {
            $b->email_body = trim((string) $b->email_body) !== '' ? Placeholders::textToHtml((string) $b->email_body) : '';
            $b->email_format = EmailContent::FORMAT_HTML;
        }

        return view('broadcasts::form', [
            'b'         => $b,
            'files'     => $b->id ? EmailContent::files($b) : [],
            'lists'     => DB::table('broadcast_lists')->orderBy('name')->get(),
            // Письма — только из почтовых ящиков, не из служебных ящиков ботов.
            'mailboxes' => Mailbox::whereNotIn('id', $mailboxIds ?: [0])->orderBy('name')->get(),
            'accounts'  => array_values(array_filter(ChannelRegistry::accounts(), function ($a) {
                return $a->active;
            })),
            // Кто из них пишет первым (личный аккаунт), а кто только отвечает (бот).
            'starters'  => array_values(array_map(function ($a) {
                return (int) $a->id;
            }, array_filter(ChannelRegistry::accounts(), function ($a) {
                return Sender::startsChats($a);
            }))),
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
