<?php

namespace Modules\Telegram\Services;

use App\Conversation;
use GuzzleHttp\Client;
use Illuminate\Http\Request;
use Modules\Channels\Contracts\ChannelDriver;
use Modules\Channels\Services\ChannelSettings;

/**
 * Канал Telegram: клиенты пишут боту, переписка попадает в общий ящик.
 *
 * Бот видит только то, что написали ему самому. Чтобы в систему попадали сообщения,
 * адресованные личному аккаунту, бота нужно подключать к аккаунту в режиме
 * «Telegram для бизнеса» — это другой вид обновлений (business_message) и отдельная
 * работа; здесь поддержан обычный режим.
 */
class TelegramDriver implements ChannelDriver
{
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

    public static function token(): string
    {
        return ChannelSettings::secret(self::KEY, 'token');
    }

    public function isConfigured(): bool
    {
        return self::token() !== '' && $this->mailboxId() > 0;
    }

    public function mailboxId(): ?int
    {
        return (int) ChannelSettings::get(self::KEY, 'mailbox_id', '0') ?: null;
    }

    /**
     * Telegram присылает заданный нами секрет заголовком при каждом запросе.
     * Без этой проверки вебхук открыт всему интернету: кто угодно мог бы залить
     * в переписку компании что угодно от имени любого «клиента».
     */
    public function verify(Request $request): bool
    {
        $secret = ChannelSettings::webhookSecret(self::KEY);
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
        if ($chatId === '' || self::token() === '') {
            return false;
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
                \Log::error('[telegram] вложение в ответе: '.$e->getMessage());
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
            $response = $this->client()->get(self::API.'/file/bot'.self::token().'/'.$path);

            return (string) $response->getBody();
        } catch (\Throwable $e) {
            \Log::error('[telegram] скачивание файла: '.$e->getMessage());

            return null;
        }
    }

    /** Отправка вложения ответа: одним методом на все типы, чтобы файл дошёл как есть. */
    private function upload(string $chatId, $attachment): bool
    {
        $content = method_exists($attachment, 'getFileContents') ? $attachment->getFileContents() : null;
        if (!$content) {
            return false;
        }
        try {
            $response = $this->client()->post(self::API.'/bot'.self::token().'/sendDocument', [
                'multipart' => [
                    ['name' => 'chat_id', 'contents' => $chatId],
                    ['name' => 'document', 'contents' => $content,
                     'filename' => $attachment->file_name ?: 'file'],
                ],
            ]);

            return $response->getStatusCode() === 200;
        } catch (\Throwable $e) {
            \Log::error('[telegram] отправка вложения: '.$e->getMessage());

            return false;
        }
    }

    /** Вызов метода Telegram. Возвращает разобранный ответ или null при неудаче. */
    public function call(string $method, array $params = []): ?array
    {
        if (self::token() === '') {
            return null;
        }
        try {
            $response = $this->client()->post(self::API.'/bot'.self::token().'/'.$method, [
                'form_params' => $params,
            ]);
            $data = json_decode((string) $response->getBody(), true);
            if (!is_array($data) || empty($data['ok'])) {
                \Log::error('[telegram] '.$method.': '.json_encode($data, JSON_UNESCAPED_UNICODE));

                return null;
            }

            return $data;
        } catch (\Throwable $e) {
            \Log::error('[telegram] '.$method.': '.$e->getMessage());

            return null;
        }
    }

    private function client(): Client
    {
        return new Client(['timeout' => 30, 'connect_timeout' => 10, 'http_errors' => false]);
    }
}
