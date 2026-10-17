<?php

namespace Modules\Telegram\Services;

use App\Conversation;
use GuzzleHttp\Client;
use Illuminate\Http\Request;
use Modules\Channels\Contracts\ChannelDriver;
use Modules\Channels\Contracts\HasAccount;

/**
 * Канал Telegram: клиенты пишут боту, переписка попадает в раздел «Мессенджеры».
 * Ботов может быть несколько: каждый — отдельное подключение со своим токеном и ящиком.
 *
 * Бот видит только то, что написали ему самому. Чтобы в систему попадали сообщения,
 * адресованные личному аккаунту, бота нужно подключать к аккаунту в режиме
 * «Telegram для бизнеса» — это другой вид обновлений (business_message) и отдельная
 * работа; здесь поддержан обычный режим.
 */
class TelegramDriver implements ChannelDriver
{
    use HasAccount;

    /** Текст последней ошибки Telegram — чтобы сказать человеку причину, а не «не вышло». */
    private $lastError = '';

    const KEY = 'telegram';

    /** Код канала: в допустимых границах 100–255 (поле в базе однобайтовое). */
    const CODE = 101;

    const API = 'https://api.telegram.org';

    /** Telegram отдаёт боту файлы не крупнее 20 МБ — больше скачать физически нельзя. */
    const MAX_DOWNLOAD = 20000000;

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
        return 'Telegram';
    }

    public static function accountNoun(): string
    {
        return 'бот';
    }

    public static function accountFields(): array
    {
        return [
            [
                'name'        => 'token',
                'label'       => 'Токен бота',
                'secret'      => true,
                'placeholder' => '123456789:AA...',
                'help'        => 'Выдаёт @BotFather в Telegram: команда /newbot (новый бот) или /token (существующий). '
                    .'Хранится зашифрованным и обратно не показывается.',
            ],
            [
                'name'  => 'takeover',
                'label' => 'Бот уже подключён к другой системе — забрать его сюда',
                'type'  => 'checkbox',
                'help'  => 'У бота Telegram один адрес для сообщений. Если бот уже работает в другом месте '
                    .'(n8n, другой сервис), после подключения сообщения пойдут только сюда.',
            ],
        ];
    }

    /** Токен бота этого подключения. */
    public function token(): string
    {
        return $this->account ? $this->account->secret('token') : '';
    }

    public function isConfigured(): bool
    {
        return $this->token() !== '';
    }

    public function prepare(array $input): string
    {
        $token = trim((string) ($input['token'] ?? ''));
        // Токен выглядит как «123456789:AA...». Проверяем сразу, иначе канал будет молча
        // не работать, а причина выяснится через неделю.
        if (!preg_match('/^\d{6,}:[A-Za-z0-9_\-]{20,}$/', $token)) {
            throw new \RuntimeException('Токен не похож на выданный @BotFather: он выглядит как 123456789:AA…');
        }
        $this->account->setSecret('token', $token);

        $me = $this->call('getMe');
        if (!$me || empty($me['result']['id'])) {
            throw new \RuntimeException('Telegram не узнал этот токен'
                .($this->lastError !== '' ? ': '.$this->lastError : '').'. Проверьте, что скопировали его целиком.');
        }
        $username = (string) ($me['result']['username'] ?? '');
        $this->account->setSetting('identity', (string) $me['result']['id']);
        $this->account->setSetting('username', $username);

        // У бота один адрес для сообщений. Молча перенастроить бота, который уже работает
        // в другой системе, значит тихо оставить ту систему без сообщений.
        $info = $this->call('getWebhookInfo');
        $current = (string) ($info['result']['url'] ?? '');
        if ($current !== '' && empty($input['takeover'])) {
            $host = parse_url($current, PHP_URL_HOST) ?: $current;
            throw new \RuntimeException('@'.$username.' уже получает сообщения в другой системе ('.$host.'). '
                .'Если его нужно перенести сюда — отметьте «забрать его сюда».');
        }

        return $username !== '' ? '@'.$username : (string) ($me['result']['first_name'] ?? 'Telegram-бот');
    }

    /** Сказать Telegram, куда слать сообщения. Секрет передаётся тем же вызовом. */
    public function connect(): void
    {
        $result = $this->call('setWebhook', [
            'url'             => $this->account->webhookUrl(),
            'secret_token'    => $this->account->webhookSecret(),
            // Нас интересуют только сообщения: лишние обновления — лишняя нагрузка.
            'allowed_updates' => json_encode(['message']),
            // Старые необработанные обновления при переподключении не нужны:
            // иначе после паузы в переписку разом упадёт всё, что копилось.
            'drop_pending_updates' => 'true',
        ]);
        if ($result === null) {
            throw new \RuntimeException('Telegram не принял адрес системы'
                .($this->lastError !== '' ? ': '.$this->lastError : '')
                .'. Система должна быть открыта снаружи по https.');
        }
    }

    public function disconnect(): void
    {
        $this->call('deleteWebhook', ['drop_pending_updates' => 'false']);
    }

    /** Состояние спрашиваем у самого Telegram: запись в базе могла разойтись с ним. */
    public function status(): array
    {
        if (!$this->isConfigured()) {
            return ['ok' => false, 'text' => 'нет токена', 'details' => []];
        }
        $info = $this->call('getWebhookInfo');
        if (!$info) {
            return ['ok' => false, 'text' => 'Telegram не отвечает'.($this->lastError !== '' ? ': '.$this->lastError : ''), 'details' => []];
        }
        $live = (string) ($info['result']['url'] ?? '');
        $details = [];
        if (!empty($info['result']['last_error_message'])) {
            $details['Последняя ошибка'] = (string) $info['result']['last_error_message'];
        }
        if (!empty($info['result']['pending_update_count'])) {
            $details['Ждут доставки'] = (string) $info['result']['pending_update_count'];
        }
        // Старый адрес без номера подключения тоже наш — бот, подключённый до появления
        // нескольких ботов, работает через него.
        $ours = [$this->account->webhookUrl(), rtrim((string) config('app.url'), '/').'/channels/webhook/'.self::KEY];
        if ($live !== '' && in_array($live, $ours, true)) {
            return ['ok' => true, 'text' => 'подключён', 'details' => $details];
        }
        if ($live !== '') {
            $details['Адрес сейчас'] = $live;

            return ['ok' => false, 'text' => 'бот получает сообщения в другой системе', 'details' => $details];
        }

        return ['ok' => false, 'text' => 'не подключён — сообщения в систему не идут', 'details' => $details];
    }

    /**
     * Telegram присылает заданный нами секрет заголовком при каждом запросе.
     * Без этой проверки вебхук открыт всему интернету: кто угодно мог бы залить
     * в переписку компании что угодно от имени любого «клиента».
     */
    public function verify(Request $request): bool
    {
        $secret = $this->account ? $this->account->secret('webhook_secret') : '';
        $got = (string) $request->header('X-Telegram-Bot-Api-Secret-Token');

        return $secret !== '' && $got !== '' && hash_equals($secret, $got);
    }

    public function receive(Request $request): ?array
    {
        $message = $request->input('message');
        if (!is_array($message)) {
            // Правки, реакции, статусы — всё, что не новое сообщение, нас не касается.
            return null;
        }

        $from = is_array($message['from'] ?? null) ? $message['from'] : [];
        $name = trim(($from['first_name'] ?? '').' '.($from['last_name'] ?? ''));
        if ($name === '') {
            $name = isset($from['username']) ? '@'.$from['username'] : 'Клиент Telegram';
        }

        $text = (string) ($message['text'] ?? $message['caption'] ?? '');
        $attachments = $this->downloadFiles($message);

        // Голосовое или кружок без подписи: текста нет, но сообщение не пустое.
        if ($text === '' && !$attachments) {
            $text = $this->describeUnsupported($message);
            if ($text === '') {
                return null;
            }
        }

        return [
            'external_id'         => (string) ($message['chat']['id'] ?? ''),
            'name'                => $name,
            'text'                => $text,
            'subject'             => 'Telegram: '.$name,
            // По @имени человека находят, когда в список рассылки вписали «@ivan».
            'username'            => (string) ($from['username'] ?? ''),
            'created_at'          => isset($message['date'])
                ? date('Y-m-d H:i:s', (int) $message['date'])
                : now(),
            // По нему отсекается повторная доставка: Telegram шлёт вебхук снова,
            // пока не получит ответ, и без этого сообщение удвоится в переписке.
            'external_message_id' => (string) ($message['message_id'] ?? ''),
            'attachments'         => $attachments,
        ];
    }

    public function send(Conversation $conversation, string $text, array $attachments = []): bool
    {
        $chatId = (string) (optional($conversation->customer)->channel_id ?? '');
        if ($chatId === '' || $this->token() === '') {
            return false;
        }

        // Одна картинка и короткий текст — одним сообщением: фото с подписью. Так их
        // присылают люди, и так рассылка с картинкой не распадается на два сообщения.
        if (count($attachments) === 1 && trim($text) !== '' && mb_strlen($text) <= self::MAX_CAPTION
            && $this->isPhoto(reset($attachments))) {
            try {
                return $this->upload($chatId, reset($attachments), $text);
            } catch (\Throwable $e) {
                \Log::error('[telegram] фото с подписью: '.$this->redact($e->getMessage()));

                return false;
            }
        }

        $ok = true;
        if (trim($text) !== '') {
            $ok = $this->call('sendMessage', [
                'chat_id'    => $chatId,
                'text'       => mb_substr($text, 0, 4096),   // предел Telegram на сообщение
                // Текст отдаём как есть: ответ сотрудника — не разметка Telegram,
                // и попытка разобрать его как Markdown ломает сообщение на символах < и *.
            ]) !== null;
        }

        foreach ($attachments as $attachment) {
            try {
                $sent = $this->upload($chatId, $attachment);
            } catch (\Throwable $e) {
                \Log::error('[telegram] вложение в ответе: '.$this->redact($e->getMessage()));
                $sent = false;
            }
            $ok = $ok && $sent;
        }

        return $ok;
    }

    /** Файлы сообщения: фото, документ, голосовое, видео, кружок. */
    private function downloadFiles(array $message): array
    {
        $files = [];

        if (!empty($message['photo']) && is_array($message['photo'])) {
            // Telegram отдаёт фото в нескольких размерах: берём самый крупный.
            $photo = end($message['photo']);
            $files[] = ['id' => $photo['file_id'] ?? '', 'name' => 'photo.jpg', 'mime' => 'image/jpeg',
                        'size' => (int) ($photo['file_size'] ?? 0)];
        }
        foreach (['document', 'video', 'audio', 'voice', 'video_note', 'animation'] as $kind) {
            if (empty($message[$kind]) || !is_array($message[$kind])) {
                continue;
            }
            $f = $message[$kind];
            $files[] = [
                'id'   => $f['file_id'] ?? '',
                'name' => (string) ($f['file_name'] ?? $this->defaultName($kind, $f)),
                'mime' => (string) ($f['mime_type'] ?? 'application/octet-stream'),
                'size' => (int) ($f['file_size'] ?? 0),
            ];
        }

        $out = [];
        foreach ($files as $f) {
            if ($f['id'] === '') {
                continue;
            }
            if ($f['size'] > self::MAX_DOWNLOAD) {
                \Log::error('[telegram] файл «'.$f['name'].'» крупнее 20 МБ — Telegram не отдаёт его боту');
                continue;
            }
            $content = $this->fetchFile($f['id']);
            if ($content === null) {
                continue;
            }
            $out[] = ['name' => $f['name'], 'mime' => $f['mime'], 'content' => $content];
        }

        return $out;
    }

    private function defaultName(string $kind, array $file): string
    {
        $map = ['voice' => 'voice.ogg', 'video_note' => 'video_note.mp4', 'video' => 'video.mp4',
                'audio' => 'audio.mp3', 'animation' => 'animation.mp4'];

        return $map[$kind] ?? ('file_'.($file['file_unique_id'] ?? 'unknown'));
    }

    /** Что показать, если пришло то, чего мы не умеем принимать файлом. */
    private function describeUnsupported(array $message): string
    {
        foreach (['sticker' => 'Стикер', 'location' => 'Геопозиция', 'contact' => 'Контакт',
                  'poll' => 'Опрос', 'venue' => 'Место'] as $key => $label) {
            if (!empty($message[$key])) {
                return '['.$label.' — откройте диалог в Telegram, чтобы посмотреть]';
            }
        }

        return '';
    }

    private function fetchFile(string $fileId): ?string
    {
        $info = $this->call('getFile', ['file_id' => $fileId]);
        $path = $info['result']['file_path'] ?? '';
        if ($path === '') {
            return null;
        }
        try {
            $response = $this->client()->get(self::API.'/file/bot'.$this->token().'/'.$path);

            return (string) $response->getBody();
        } catch (\Throwable $e) {
            \Log::error('[telegram] скачивание файла: '.$this->redact($e->getMessage()));

            return null;
        }
    }

    /** Telegram принимает фото методом sendPhoto не крупнее 10 МБ. */
    const MAX_PHOTO = 10000000;

    /** Подпись к фото у Telegram короче обычного сообщения. */
    const MAX_CAPTION = 1024;

    /** Сколько помнить номер загруженной картинки: дней. */
    const FILE_ID_DAYS = 30;

    private function isPhoto($attachment): bool
    {
        return is_object($attachment) && strpos((string) ($attachment->mime_type ?? ''), 'image/') === 0
            && (int) ($attachment->size ?? 0) <= self::MAX_PHOTO;
    }

    /**
     * Отправка вложения ответа.
     *
     * Картинку шлём как фото: документом она приходит клиенту файлом, который надо
     * открывать отдельно, — в чате это выглядит странно. Если Telegram фото не принял
     * (слишком большое или формат не тот), отправляем тот же файл документом.
     *
     * Одну и ту же картинку (рассылка на сотни человек) второй раз не загружаем:
     * Telegram выдаёт загруженному файлу номер, и дальше фото отправляется по номеру —
     * мгновенно и без лишнего трафика.
     */
    private function upload(string $chatId, $attachment, string $caption = ''): bool
    {
        $content = method_exists($attachment, 'getFileContents') ? $attachment->getFileContents() : null;
        if (!$content) {
            $this->lastError = 'файл вложения не найден на сервере';

            return false;
        }
        $name = (string) ($attachment->file_name ?: 'file');
        $mime = (string) ($attachment->mime_type ?? '');
        $caption = mb_substr($caption, 0, self::MAX_CAPTION);

        if (strpos($mime, 'image/') === 0 && strlen($content) <= self::MAX_PHOTO) {
            $cacheKey = 'telegram:photo:'.($this->account ? $this->account->id : 0).':'.md5($content);
            $fileId = (string) \Cache::get($cacheKey, '');
            if ($fileId !== '') {
                $params = ['chat_id' => $chatId, 'photo' => $fileId];
                if ($caption !== '') {
                    $params['caption'] = $caption;
                }
                if ($this->call('sendPhoto', $params) !== null) {
                    return true;
                }
                \Cache::forget($cacheKey);   // номер устарел — загрузим заново
            }
            $result = $this->post('sendPhoto', $chatId, 'photo', $content, $name, $caption);
            if ($result !== null) {
                $sizes = $result['result']['photo'] ?? [];
                $last = is_array($sizes) && $sizes ? end($sizes) : null;
                if (!empty($last['file_id'])) {
                    \Cache::put($cacheKey, (string) $last['file_id'], self::FILE_ID_DAYS * 24 * 60);
                }

                return true;
            }
        }

        return $this->post('sendDocument', $chatId, 'document', $content, $name, $caption) !== null;
    }

    /** Загрузка файла. Возвращает ответ Telegram или null при неудаче. */
    private function post(string $method, string $chatId, string $field, string $content, string $name, string $caption = ''): ?array
    {
        try {
            $parts = [
                ['name' => 'chat_id', 'contents' => $chatId],
                ['name' => $field, 'contents' => $content, 'filename' => $name],
            ];
            if ($caption !== '') {
                $parts[] = ['name' => 'caption', 'contents' => $caption];
            }
            $response = $this->client()->post(self::API.'/bot'.$this->token().'/'.$method, ['multipart' => $parts]);
            $body = (string) $response->getBody();
            $data = json_decode($body, true);
            if ($response->getStatusCode() === 200 && is_array($data) && !empty($data['ok'])) {
                return $data;
            }
            $this->lastError = (string) ($data['description'] ?? ('ответ '.$response->getStatusCode()));
            \Log::error('[telegram] '.$method.': '.$this->redact($body));

            return null;
        } catch (\Throwable $e) {
            $this->lastError = 'нет связи с Telegram';
            \Log::error('[telegram] '.$method.': '.$this->redact($e->getMessage()));

            return null;
        }
    }

    /** Причина последней неудачи — для отчёта рассылки и заметки в чате. */
    public function lastError(): string
    {
        return $this->lastError;
    }

    public function redact(string $text): string
    {
        $token = $this->token();

        return $token !== '' ? str_replace($token, '<токен>', $text) : $text;
    }

    /** Вызов метода Telegram. Возвращает разобранный ответ или null при неудаче. */
    public function call(string $method, array $params = []): ?array
    {
        $this->lastError = '';
        if ($this->token() === '') {
            return null;
        }
        try {
            $response = $this->client()->post(self::API.'/bot'.$this->token().'/'.$method, [
                'form_params' => $params,
            ]);
            $data = json_decode((string) $response->getBody(), true);
            if (!is_array($data) || empty($data['ok'])) {
                $this->lastError = (string) ($data['description'] ?? ('ответ '.$response->getStatusCode()));
                \Log::error('[telegram] '.$method.': '.$this->redact((string) json_encode($data, JSON_UNESCAPED_UNICODE)));

                return null;
            }

            return $data;
        } catch (\Throwable $e) {
            $this->lastError = 'нет связи с Telegram';
            \Log::error('[telegram] '.$method.': '.$this->redact($e->getMessage()));

            return null;
        }
    }

    private function client(): Client
    {
        return new Client(['timeout' => 30, 'connect_timeout' => 10, 'http_errors' => false]);
    }
}
