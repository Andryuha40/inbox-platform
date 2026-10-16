# Каналы: как подключить мессенджер

Почта работает из коробки. Всё остальное — мессенджеры, формы на сайте, чаты —
приходит через модуль `Channels`. Сам он ни одного мессенджера не умеет: он даёт
общую основу, а конкретный канал добавляется драйвером — отдельным модулем
на несколько десятков строк.

## Что берёт на себя основа

- **Адрес для вебхука**: `https://ваш-домен/channels/webhook/<ключ драйвера>`.
  Вне проверки CSRF (запрос приходит снаружи, без формы), подлинность проверяет сам драйвер.
  Частота запросов ограничена, неизвестный ключ отвечает 404 без подробностей.
- **Приём в переписку** (`Services\Intake`): находит клиента по каналу и идентификатору,
  продолжает открытый диалог или заводит новый, сохраняет вложения и зажигает скрепку.
- **Защита от повторов**: мессенджер переотправляет вебхук, пока не получит ответ.
  Драйвер передаёт `external_message_id`, и повтор отсекается — иначе одно сообщение
  клиента ляжет в переписку дважды.
- **Отправка ответа** (`Services\Outgoing`): ядро для диалогов-чатов не шлёт писем,
  а поднимает действие `chat_conversation.send_reply`. Outgoing разбирает разметку
  в простой текст, вызывает драйвер и — если доставить не удалось — оставляет заметку
  прямо в диалоге. Молчаливая потеря ответа хуже любой ошибки: сотрудник уверен,
  что клиент прочитал.
- **Хранение токенов** (`Services\ChannelSettings`): секреты лежат в базе зашифрованными.
- **Название канала** в карточке диалога — через фильтр ядра `channel.name`.
- **Вкладка «Управление → Настройки → Каналы»**: список драйверов, их состояние и адреса.

## Чего основа не делает

- Не скачивает файлы у мессенджера: драйвер отдаёт готовые байты, потому что
  у каждого канала своё хранилище и свои ссылки.
- Не знает про правила инициации. Telegram-бот может писать тому, кто сам начал диалог;
  у WhatsApp ответ вне 24 часов возможен только шаблоном. Это забота драйвера.
- Не показывает статусы доставки и прочтения.

## Код канала: от 100 до 255

Поле канала в базе ядра однобайтовое. Код больше 255 молча превратится в 255 —
и сообщения разных каналов смешаются в одной переписке. Коды ниже 100 заняты ядром
и покупными модулями. Драйвер с кодом вне границ Channels не подключит и напишет
об этом в журнал.

## Драйвер: минимальный пример

Пример для Telegram. В поставку он не входит — это образец, который нужно проверить
на своей установке.

`modules/Telegram/TelegramDriver.php`:

```php
<?php

namespace Modules\Telegram;

use App\Conversation;
use Illuminate\Http\Request;
use Modules\Channels\Contracts\ChannelDriver;
use Modules\Channels\Services\ChannelSettings;

class TelegramDriver implements ChannelDriver
{
    const KEY = 'telegram';

    public static function code(): int { return 101; }          // 100–255
    public static function key(): string { return self::KEY; }
    public static function title(): string { return 'Telegram'; }

    public function isConfigured(): bool
    {
        return ChannelSettings::hasSecret(self::KEY, 'token') && $this->mailboxId() > 0;
    }

    public function mailboxId(): ?int
    {
        return (int) ChannelSettings::get(self::KEY, 'mailbox_id', '0') ?: null;
    }

    // Telegram присылает заданный вами секрет заголовком при каждом запросе.
    // Без этой проверки вебхук открыт всему интернету.
    public function verify(Request $request): bool
    {
        $secret = ChannelSettings::webhookSecret(self::KEY);

        return hash_equals($secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token'));
    }

    public function receive(Request $request): ?array
    {
        $message = $request->input('message');
        if (!is_array($message)) {
            return null;   // служебное уведомление, сообщения нет
        }
        $from = $message['from'] ?? [];
        $name = trim(($from['first_name'] ?? '').' '.($from['last_name'] ?? ''));

        return [
            'external_id'         => (string) ($message['chat']['id'] ?? ''),
            'name'                => $name !== '' ? $name : ('@'.($from['username'] ?? 'telegram')),
            'text'                => (string) ($message['text'] ?? $message['caption'] ?? ''),
            'subject'             => 'Telegram: '.($name !== '' ? $name : ($from['username'] ?? '')),
            // Без этого повторная доставка удвоит сообщение в переписке.
            'external_message_id' => (string) ($message['message_id'] ?? ''),
            'attachments'         => $this->downloadFiles($message),
        ];
    }

    public function send(Conversation $conversation, string $text, array $attachments = []): bool
    {
        $chatId = $conversation->customer->channel_id ?? '';
        if ($chatId === '') {
            return false;
        }
        $token = ChannelSettings::secret(self::KEY, 'token');
        $response = \Http::timeout(15)->post("https://api.telegram.org/bot{$token}/sendMessage", [
            'chat_id' => $chatId,
            'text'    => $text,
        ]);

        return $response->successful();
    }

    /** Файлы скачиваются драйвером: у каждого канала своё хранилище. */
    private function downloadFiles(array $message): array
    {
        // getFile -> file_path -> https://api.telegram.org/file/bot<token>/<file_path>
        return [];
    }
}
```

Провайдер модуля объявляет драйвер и подписывается на отправку ответов:

```php
public function boot()
{
    \Eventy::addFilter('channels.drivers', function ($drivers) {
        $drivers[] = \Modules\Telegram\TelegramDriver::class;

        return $drivers;
    }, 20, 1);

    // Одна строка вместо собственной обработки ответов: отбор нужных сообщений,
    // разбор разметки и заметка при неудаче уже внутри.
    \Modules\Channels\Services\Outgoing::listen(\Modules\Telegram\TelegramDriver::class);
}
```

## Проверка

Основа проверяется своим скриптом — он не трогает рабочую переписку и убирает за собой:

```bash
docker exec -u nginx inbox-app php /data/scripts/channels-selftest.php
```

Проверяются приём с вложением, отсечение повтора, продолжение диалога, заметка о
недоставленном ответе и то, что драйвер не трогает чужой канал.

Сам драйвер проверяется так:

1. Включите модуль: `bash scripts/install-modules.sh Telegram`.
2. Вкладка «Каналы» должна показать канал и адрес вебхука.
3. Пропишите адрес в мессенджере (у Telegram — метод `setWebhook` с тем же секретом).
4. Напишите боту — сообщение должно появиться в выбранном ящике как диалог-чат.
5. Ответьте из системы — ответ должен прийти в мессенджер.
6. Отключите интернет у бота и ответьте ещё раз — в диалоге должна появиться заметка
   о недоставленном ответе. Это важнее, чем кажется: так сотрудник узнает о провале сам.

```bash
docker exec inbox-app tail -50 /logs/laravel/laravel.log | grep channels
```

## О чём стоит подумать до подключения

- **Вложения.** Пример выше принимает только текст. Скачивание файлов — отдельная работа
  в драйвере, и на ней обычно всплывают ограничения размера у мессенджера.
- **WhatsApp.** Без официального Business API подключение идёт через сторонний шлюз,
  который оплачивается отдельно и живёт по своим правилам. Это внешняя зависимость:
  шлюз отвалится — канал замолчит. Официальный путь требует верификации бизнеса
  и оплаты за разговоры.
- **Кто кому пишет первым.** Мессенджеры ограничивают отправку клиенту вне окна после
  его сообщения. Для исходящих рассылок канал не годится.
