# Каналы: как подключить мессенджер

Почта работает из коробки. Всё остальное — мессенджеры, формы на сайте, чаты —
приходит через модуль `Channels`. Сам он ни одного мессенджера не умеет: он даёт
общее место, а конкретный канал добавляется драйвером — отдельным модулем
на несколько десятков строк.

## Что уже готово

- **Адрес для вебхука**: `https://ваш-домен/channels/webhook/<ключ драйвера>`.
  Вне проверки CSRF (запрос приходит снаружи, без формы), подлинность проверяет сам драйвер.
- **Приём в переписку** (`Modules\Channels\Services\Intake`): находит клиента по связке
  «канал + идентификатор», продолжает открытый диалог или заводит новый, кладёт сообщение.
- **Название канала** в карточке диалога — через фильтр ядра `channel.name`.
- **Отправка ответа обратно**: когда сотрудник отвечает в диалоге-чате, ядро не шлёт
  письмо, а поднимает действие `chat_conversation.send_reply`. Драйвер слушает его и
  отправляет текст в мессенджер.
- **Вкладка «Управление → Настройки → Каналы»**: список драйверов, их состояние и адреса вебхуков.

## Драйвер: минимальный пример

Пример для Telegram. В поставку он не входит — это образец, который нужно проверить
на своей установке.

`modules/Telegram/TelegramDriver.php`:

```php
<?php

namespace Modules\Telegram;

use App\Conversation;
use App\Option;
use Illuminate\Http\Request;
use Modules\Channels\Contracts\ChannelDriver;

class TelegramDriver implements ChannelDriver
{
    // Код канала: от 100 и выше, меньшие заняты ядром и покупными модулями.
    public static function code(): int { return 101; }
    public static function key(): string { return 'telegram'; }
    public static function title(): string { return 'Telegram'; }

    public function isConfigured(): bool
    {
        return (string) Option::get('telegram.token', '') !== '' && $this->mailboxId() > 0;
    }

    public function mailboxId(): ?int
    {
        return (int) Option::get('telegram.mailbox_id', 0) ?: null;
    }

    // Telegram разрешает задать секрет, который присылает заголовком при каждом запросе.
    // Без этой проверки вебхук открыт всему интернету.
    public function verify(Request $request): bool
    {
        $secret = (string) Option::get('telegram.secret', '');

        return $secret !== ''
            && hash_equals($secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token'));
    }

    public function receive(Request $request): ?array
    {
        $message = $request->input('message');
        if (!is_array($message) || empty($message['text'])) {
            return null;   // служебное уведомление, сообщения нет
        }
        $from = $message['from'] ?? [];
        $name = trim(($from['first_name'] ?? '').' '.($from['last_name'] ?? ''));

        return [
            'external_id' => (string) ($message['chat']['id'] ?? ''),
            'name'        => $name !== '' ? $name : ('@'.($from['username'] ?? 'telegram')),
            'text'        => (string) $message['text'],
            'subject'     => 'Telegram: '.($name !== '' ? $name : $from['username'] ?? ''),
        ];
    }

    public function send(Conversation $conversation, string $text): bool
    {
        $chatId = $conversation->customer->channel_id ?? '';
        if ($chatId === '') {
            return false;
        }
        $token = (string) Option::get('telegram.token', '');
        $response = \Http::timeout(15)->post("https://api.telegram.org/bot{$token}/sendMessage", [
            'chat_id' => $chatId,
            'text'    => $text,
        ]);

        return $response->successful();
    }
}
```

Провайдер модуля объявляет драйвер и подписывается на отправку ответа:

```php
public function boot()
{
    \Eventy::addFilter('channels.drivers', function ($drivers) {
        $drivers[] = \Modules\Telegram\TelegramDriver::class;

        return $drivers;
    }, 20, 1);

    // Ответ сотрудника в диалоге-чате: ядро зовёт это действие вместо отправки письма.
    \Eventy::addAction('chat_conversation.send_reply', function ($conversation, $threads, $customer) {
        if ((int) $conversation->channel !== \Modules\Telegram\TelegramDriver::code()) {
            return;   // чужой канал
        }
        $driver = new \Modules\Telegram\TelegramDriver();
        foreach (array_reverse($threads) as $thread) {
            $driver->send($conversation, strip_tags($thread->body));
        }
    }, 20, 3);
}
```

## Проверка драйвера

1. Включите модуль: `bash scripts/install-modules.sh Telegram`.
2. Вкладка «Каналы» должна показать канал и адрес вебхука.
3. Пропишите адрес в мессенджере (у Telegram — метод `setWebhook` с тем же секретом).
4. Напишите боту — сообщение должно появиться в выбранном ящике как диалог-чат.
5. Ответьте из системы — ответ должен прийти в мессенджер.
6. Если что-то не дошло, смотрите журнал: все отказы приёмник пишет туда и отвечает
   мессенджеру «принято», чтобы тот не завалил сервер повторами.

```bash
docker exec inbox-app tail -50 /logs/laravel/laravel.log | grep channels
```

## О чём стоит подумать до подключения

- **Вложения.** Пример выше принимает только текст. Файлы придётся скачивать у
  мессенджера и класть во вложения диалога — это заметно больше кода.
- **WhatsApp.** Без официального Business API подключение идёт через сторонний шлюз,
  который оплачивается отдельно и живёт по своим правилам. Это внешняя зависимость:
  шлюз отвалится — канал замолчит.
- **Кто кому пишет первым.** Мессенджеры запрещают писать клиенту первым вне
  ограниченного окна после его сообщения. Для исходящих рассылок канал не годится.
