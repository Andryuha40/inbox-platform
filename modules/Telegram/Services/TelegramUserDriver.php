<?php

namespace Modules\Telegram\Services;

use App\Conversation;
use Illuminate\Http\Request;
use Modules\Channels\Contracts\ChannelDriver;
use Modules\Channels\Contracts\HasAccount;
use Modules\Channels\Contracts\NeedsInput;
use Modules\Channels\Contracts\StartsChats;

/**
 * Личный аккаунт Telegram: переписка человека (не бота) — в разделе «Мессенджеры».
 *
 * В отличие от бота, личный аккаунт видит все личные сообщения и может написать первым —
 * по @имени или номеру телефона. Работает через шлюз (UserGate, контейнер tguser): тот
 * держит соединение с Telegram и отдаёт сообщения вебхуком, как боты.
 *
 * Вход — в три шага, как в приложении Telegram: номер → код, присланный в Telegram →
 * облачный пароль, если включён. Код и пароль идут прямо в шлюз и нигде не хранятся.
 *
 * В систему попадают только личные чаты с людьми: группы, каналы, боты и служебные
 * сообщения Telegram (коды входа) отсекает шлюз.
 */
class TelegramUserDriver implements ChannelDriver, StartsChats
{
    use HasAccount;

    const KEY = 'tguser';

    /** Код канала: в границах 100–255, не пересекается с ботами (101). */
    const CODE = 102;

    /** Предел файла: столько шлюз скачивает и столько готов отправить за раз. */
    const MAX_FILE = 20000000;

    /** Незнакомым людям — не чаще: личный аккаунт, пишущий многим подряд, Telegram блокирует. */
    const NEW_CHATS_PER_MINUTE = 2;

    private $lastError = '';
    private $lastErrorCode = '';

    /**
     * Показывать ли этот вид подключения: шлюз включён на сервере или аккаунт уже
     * подключали (тогда его переписка должна оставаться видна, даже если шлюз выключили).
     */
    public static function available(): bool
    {
        if (UserGate::installed()) {
            return true;
        }
        try {
            return \Modules\Channels\Entities\ChannelAccount::where('driver', self::KEY)->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function code(): int
    {
        return self::CODE;
    }

    public static function key(): string
    {
        return self::KEY;
    }

    public static function title(): string
    {
        return 'Telegram — личный аккаунт';
    }

    public static function accountNoun(): string
    {
        return 'аккаунт';
    }

    public static function accountIntro(): string
    {
        return 'Личная переписка аккаунта Telegram появится в «Мессенджерах», отвечать можно отсюда, '
            .'писать первым — по @имени или номеру. Попадают только личные чаты с людьми: группы, каналы '
            .'и боты — нет. Для входа нужны api_id и api_hash: зайдите на my.telegram.org своим номером, '
            .'откройте «API development tools» и создайте приложение (название любое).';
    }

    public static function privateByDefault(): bool
    {
        return true;
    }

    public static function accountFields(): array
    {
        return [
            [
                'name'        => 'phone',
                'label'       => 'Номер телефона аккаунта',
                'placeholder' => '+7 999 123-45-67',
                'help'        => 'На этот номер зарегистрирован Telegram. Код для входа придёт в само приложение Telegram.',
            ],
            [
                'name'        => 'api_id',
                'label'       => 'api_id',
                'placeholder' => '1234567',
                'help'        => 'С my.telegram.org → API development tools.',
            ],
            [
                'name'        => 'api_hash',
                'label'       => 'api_hash',
                'secret'      => true,
                'placeholder' => '0123456789abcdef0123456789abcdef',
                'help'        => 'Там же. Хранится зашифрованным и обратно не показывается.',
            ],
        ];
    }

    public function isConfigured(): bool
    {
        return $this->account && (string) $this->account->setting('identity', '') !== '';
    }

    public function prepare(array $input): string
    {
        if (!UserGate::installed()) {
            throw new \RuntimeException('На сервере не включена служба личного аккаунта Telegram. '
                .'Её включает администратор сервера — см. docs/channels.md, раздел «Личный аккаунт».');
        }
        $phone = preg_replace('/\D+/', '', (string) ($input['phone'] ?? ''));
        $apiId = trim((string) ($input['api_id'] ?? ''));
        $apiHash = strtolower(trim((string) ($input['api_hash'] ?? '')));
        if (strlen($phone) < 10) {
            throw new \RuntimeException('Номер телефона — полностью, с кодом страны: +7 999 123-45-67.');
        }
        if (!preg_match('/^\d{3,12}$/', $apiId)) {
            throw new \RuntimeException('api_id — это число, например 1234567. Его выдаёт my.telegram.org.');
        }
        if (!preg_match('/^[a-f0-9]{32}$/', $apiHash)) {
            throw new \RuntimeException('api_hash — 32 знака из цифр и букв a–f. Скопируйте его с my.telegram.org целиком.');
        }

        $login = (string) ($input['login'] ?? '');
        $code = preg_replace('/\D+/', '', (string) ($input['code'] ?? ''));
        $password = (string) ($input['password'] ?? '');

        if ($login === '') {
            $r = UserGate::call('POST', '/login/start', ['api_id' => $apiId, 'api_hash' => $apiHash, 'phone' => $phone]);
            if (empty($r['ok'])) {
                throw new \RuntimeException('Telegram не начал вход: '.$this->reason($r));
            }
            throw new NeedsInput(($r['via'] ?? '') === 'sms'
                ? 'Telegram прислал код по SMS на '.$this->maskPhone($phone).'. Введите его.'
                : 'Telegram прислал код в само приложение Telegram — в чат «Telegram» на телефоне или компьютере. Введите его.',
                [self::codeField()], ['login' => (string) $r['login']]);
        }

        if ($password !== '') {
            $r = UserGate::call('POST', '/login/password', ['login' => $login, 'password' => $password]);
            if (empty($r['ok']) && ($r['error'] ?? '') === 'password_invalid') {
                throw new NeedsInput('Облачный пароль не подошёл — попробуйте ещё раз.', [self::passwordField()], ['login' => $login]);
            }
        } else {
            if ($code === '') {
                throw new NeedsInput('Введите код из Telegram.', [self::codeField()], ['login' => $login]);
            }
            $r = UserGate::call('POST', '/login/code', ['login' => $login, 'code' => $code]);
            if (!empty($r['ok']) && ($r['status'] ?? '') === 'password') {
                throw new NeedsInput('На аккаунте включена двухэтапная проверка — введите облачный пароль Telegram.',
                    [self::passwordField()], ['login' => $login]);
            }
            if (empty($r['ok']) && ($r['error'] ?? '') === 'code_invalid') {
                throw new NeedsInput('Код не подошёл — проверьте и введите ещё раз.', [self::codeField()], ['login' => $login]);
            }
        }
        if (empty($r['ok']) || empty($r['me']['id'])) {
            throw new \RuntimeException('Войти не удалось: '.$this->reason($r));
        }

        $me = $r['me'];
        $this->account->setSetting('identity', (string) $me['id']);
        $this->account->setSetting('username', (string) ($me['username'] ?? ''));
        $this->account->setSetting('phone', $this->maskPhone((string) ($me['phone'] ?? $phone)));
        $this->account->setSetting('api_id', $apiId);
        $this->account->setSetting('login', $login);
        // Сообщения, написанные с телефона, ложатся в переписку от имени того, кто подключил.
        $this->account->setSetting('owner_user_id', (int) (auth()->id() ?: 0));
        $this->account->setSecret('api_hash', $apiHash);

        $name = trim(($me['first_name'] ?? '').' '.($me['last_name'] ?? ''));
        if (!empty($me['username'])) {
            return '@'.$me['username'];
        }

        return $name !== '' ? $name : $this->maskPhone($phone);
    }

    /** Передать шлюзу вход (если только что вошли) и адрес, куда слать сообщения. */
    public function connect(): void
    {
        $r = UserGate::call('POST', '/accounts/'.$this->account->id.'/attach', [
            'login'          => (string) $this->account->setting('login', ''),
            'api_id'         => (string) $this->account->setting('api_id', ''),
            'api_hash'       => $this->account->secret('api_hash'),
            'webhook_url'    => $this->account->webhookUrl(),
            'webhook_secret' => $this->account->webhookSecret(),
        ]);
        if (empty($r['ok'])) {
            throw new \RuntimeException('Не удалось подключить аккаунт: '.$this->reason($r));
        }
        // Номер незавершённого входа больше не нужен: вход уже стал сеансом аккаунта.
        $this->account->setSetting('login', null);
        if ($this->account->exists) {
            $this->account->save();
        }
    }

    public function disconnect(): void
    {
        UserGate::call('POST', '/accounts/'.$this->account->id.'/stop');
    }

    public function status(): array
    {
        if (!$this->isConfigured()) {
            return ['ok' => false, 'text' => 'вход не выполнен', 'details' => []];
        }
        $r = UserGate::call('GET', '/accounts/'.$this->account->id.'/status', [], 15);
        if (empty($r['ok'])) {
            return ['ok' => false, 'text' => $this->reason($r), 'details' => []];
        }
        $details = [];
        if ($this->account->setting('phone')) {
            $details['Номер'] = (string) $this->account->setting('phone');
        }
        if (!empty($r['queued'])) {
            $details['Ждут передачи в систему'] = (string) $r['queued'];
        }
        if (!empty($r['running'])) {
            return ['ok' => true, 'text' => 'подключён', 'details' => $details];
        }
        if (($r['error'] ?? '') === 'session_expired') {
            return ['ok' => false, 'text' => 'вход завершён (вышли из сеанса на телефоне?) — подключите аккаунт заново', 'details' => $details];
        }

        return ['ok' => false, 'text' => !empty($r['active']) ? 'нет связи с Telegram' : 'отключён — сообщения в систему не идут',
                'details' => $details];
    }

    /** Шлюз присылает секрет подключения с каждым сообщением. */
    public function verify(Request $request): bool
    {
        $secret = $this->account ? $this->account->secret('webhook_secret') : '';
        $got = (string) $request->header('X-Tguser-Secret');

        return $secret !== '' && $got !== '' && hash_equals($secret, $got);
    }

    public function receive(Request $request): ?array
    {
        $peer = $request->input('peer');
        if (!is_array($peer) || empty($peer['id'])) {
            return null;
        }
        $name = trim(($peer['first_name'] ?? '').' '.($peer['last_name'] ?? ''));
        if ($name === '') {
            $name = !empty($peer['username']) ? '@'.$peer['username']
                : (!empty($peer['phone']) ? '+'.$peer['phone'] : 'Клиент Telegram');
        }

        $attachments = [];
        foreach ((array) $request->input('files', []) as $f) {
            $content = base64_decode((string) ($f['data'] ?? ''), true);
            if ($content === false || $content === '') {
                continue;
            }
            $attachments[] = ['name' => (string) ($f['name'] ?? 'file'), 'mime' => (string) ($f['mime'] ?? 'application/octet-stream'),
                              'content' => $content];
        }
        $out = (bool) $request->input('out');

        return [
            'external_id'         => (string) $peer['id'],
            'name'                => $name,
            'text'                => (string) $request->input('text', ''),
            'subject'             => 'Telegram: '.$name,
            'username'            => (string) ($peer['username'] ?? ''),
            'created_at'          => $request->input('date') ? date('Y-m-d H:i:s', (int) $request->input('date')) : now(),
            'external_message_id' => (string) $request->input('message_id', ''),
            'attachments'         => $attachments,
            // Отправленное с телефона владельцем аккаунта — ответ, а не сообщение клиента.
            'direction'           => $out ? 'out' : 'in',
            'user_id'             => (int) ($this->account ? $this->account->setting('owner_user_id', 0) : 0),
        ];
    }

    public function send(Conversation $conversation, string $text, array $attachments = []): bool
    {
        $this->lastError = '';
        $this->lastErrorCode = '';
        $peer = (string) (optional($conversation->customer)->channel_id ?? '');
        if ($peer === '' || !$this->isConfigured()) {
            $this->lastError = 'аккаунт не подключён';

            return false;
        }
        $files = [];
        foreach ($attachments as $a) {
            $content = method_exists($a, 'getFileContents') ? $a->getFileContents() : null;
            if (!$content) {
                continue;
            }
            if (strlen($content) > self::MAX_FILE) {
                $this->lastError = 'файл «'.$a->file_name.'» больше 20 МБ';

                return false;
            }
            $files[] = ['name' => (string) ($a->file_name ?: 'file'), 'mime' => (string) ($a->mime_type ?? ''),
                        'data' => base64_encode($content)];
        }

        $r = UserGate::call('POST', '/accounts/'.$this->account->id.'/send',
            ['peer' => $peer, 'text' => $text, 'files' => $files], 180);
        if (empty($r['ok'])) {
            $this->lastErrorCode = (string) ($r['error'] ?? 'error');
            $this->lastError = $this->reason($r);

            return false;
        }

        return true;
    }

    public function findPerson(string $query): array
    {
        $this->lastErrorCode = '';
        $query = trim($query);
        if ($query === '') {
            throw new \RuntimeException('Кому писать: @имя, ссылка t.me/… или номер телефона.');
        }
        $r = UserGate::call('POST', '/accounts/'.$this->account->id.'/resolve', ['query' => $query], 30);
        if (empty($r['ok']) || empty($r['user']['id'])) {
            $this->lastErrorCode = (string) ($r['error'] ?? 'error');
            throw new \RuntimeException($this->reason($r));
        }
        $u = $r['user'];
        $name = trim(($u['first_name'] ?? '').' '.($u['last_name'] ?? ''));

        return [
            'external_id' => (string) $u['id'],
            'name'        => $name !== '' ? $name : (!empty($u['username']) ? '@'.$u['username'] : $query),
            'username'    => (string) ($u['username'] ?? ''),
        ];
    }

    public static function newChatsPerMinute(): int
    {
        return self::NEW_CHATS_PER_MINUTE;
    }

    /** Причина последней неудачи — для заметки в чате и отчёта рассылки. */
    public function lastError(): string
    {
        return $this->lastError;
    }

    /** Код причины: flood_wait, peer_flood, blocked, privacy… — рассылка по нему решает, ждать ли. */
    public function lastErrorCode(): string
    {
        return $this->lastErrorCode;
    }

    private function reason(array $r): string
    {
        $message = trim((string) ($r['message'] ?? ''));

        return $message !== '' ? $message : (string) ($r['error'] ?? 'неизвестная ошибка');
    }

    private function maskPhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone);

        return strlen($digits) > 6 ? '+'.substr($digits, 0, 2).'…'.substr($digits, -4) : '+'.$digits;
    }

    private static function codeField(): array
    {
        return ['name' => 'code', 'label' => 'Код из Telegram', 'placeholder' => '12345', 'autocomplete' => 'one-time-code',
                'help' => 'Никому не сообщайте этот код — им входят в ваш аккаунт.'];
    }

    private static function passwordField(): array
    {
        return ['name' => 'password', 'label' => 'Облачный пароль Telegram', 'secret' => true,
                'help' => 'Тот, что вы задали в Telegram: «Настройки → Конфиденциальность → Облачный пароль». Не сохраняется.'];
    }
}
