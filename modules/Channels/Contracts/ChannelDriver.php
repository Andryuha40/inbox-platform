<?php

namespace Modules\Channels\Contracts;

use App\Conversation;
use Illuminate\Http\Request;
use Modules\Channels\Entities\ChannelAccount;

/**
 * Договор для драйвера канала — мессенджера, формы на сайте, чего угодно,
 * откуда приходят сообщения не по почте.
 *
 * Драйвер живёт отдельным модулем и объявляет себя так:
 *
 *     \Eventy::addFilter('channels.drivers', function ($drivers) {
 *         $drivers[] = \Modules\Telegram\Services\TelegramDriver::class;
 *         return $drivers;
 *     }, 20, 1);
 *     \Modules\Channels\Services\Outgoing::listen(\Modules\Telegram\Services\TelegramDriver::class);
 *
 * Подключений у драйвера сколько угодно — например, несколько ботов Telegram. Каждое —
 * строка channel_accounts со своим служебным ящиком и своими секретами. Экземпляр
 * драйвера всегда работает от имени одного подключения: его выдаёт ChannelRegistry
 * с уже привязанным подключением (setAccount). Общие свойства (код, ключ, название)
 * — статические и от подключения не зависят. Готовая реализация привязки —
 * трейт HasAccount.
 *
 * Входящие: внешний сервис стучится на /channels/webhook/{key}/{id подключения},
 * Channels проверяет подпись через verify(), разбирает запрос через receive() и кладёт
 * сообщение в ящик подключения (Services\Intake) — с вложениями и защитой от повторов.
 *
 * Исходящие: ответ сотрудника Channels отдаёт send() того подключения, в чьём ящике
 * диалог; если отправить не удалось — оставляет в диалоге заметку.
 *
 * Подключение из интерфейса («Добавить бота»): форма строится по accountFields(),
 * введённое проверяет prepare(), адрес вебхука сообщает мессенджеру connect().
 */
interface ChannelDriver
{
    /**
     * Код канала — целое число, которым ядро помечает диалоги и клиентов.
     * Допустимо от 100 до 255. Меньшие заняты каналами ядра и покупными модулями,
     * а больше 255 не влезет: поле канала в базе однобайтовое, и код 998 молча
     * превратится в 255 — сообщения разных каналов смешаются в одной переписке.
     * Драйвер с кодом вне этих границ Channels не подключит и напишет об этом в журнал.
     */
    public static function code(): int;

    /** Короткий ключ латиницей: он попадает в адрес вебхука /channels/webhook/{key}/{id}. */
    public static function key(): string;

    /** Название для интерфейса: «Telegram», «WhatsApp». */
    public static function title(): string;

    /** Как называть одно подключение в интерфейсе: «бот», «номер», «форма». */
    public static function accountNoun(): string;

    /**
     * Поля формы «Добавить подключение»:
     *
     *     [['name' => 'token', 'label' => 'Токен бота', 'secret' => true,
     *       'placeholder' => '123456789:AA...', 'help' => 'Выдаёт @BotFather']]
     */
    public static function accountFields(): array;

    public function setAccount(ChannelAccount $account): void;

    public function account(): ?ChannelAccount;

    /**
     * Проверить введённое в форме и записать в подключение (секреты — setSecret()).
     * Подключение ещё не сохранено. Вернуть имя для интерфейса («@shop_bot»).
     * Если введено не то — бросить \RuntimeException с понятным человеку текстом.
     * Отпечаток подключения (номер бота) положить в setting 'identity':
     * Channels не даст подключить один и тот же бот дважды.
     */
    public function prepare(array $input): string;

    /** Сообщить мессенджеру адрес вебхука. Неудача — \RuntimeException с причиной. */
    public function connect(): void;

    /** Попросить мессенджер больше не слать сообщения. Переписка остаётся на месте. */
    public function disconnect(): void;

    /**
     * Состояние для настроек — спросить у самого мессенджера:
     *     ['ok' => bool, 'text' => 'подключён', 'details' => ['Ждут доставки' => '3']]
     */
    public function status(): array;

    /** Есть ли у подключения всё нужное для работы (токен и т. п.). */
    public function isConfigured(): bool;

    /**
     * Проверка подлинности запроса: секрет в заголовке, подпись, список адресов.
     * Вернуть false — и запрос будет отклонён с кодом 403, в переписку он не попадёт.
     * Без этой проверки вебхук открыт всему интернету.
     */
    public function verify(Request $request): bool;

    /**
     * Разбор входящего запроса в простое сообщение:
     *
     *     [
     *         'external_id'         => '123456789',          // кто написал, в терминах канала
     *         'name'                => 'Иван',               // как показывать клиента
     *         'text'                => 'Здравствуйте',       // текст без разметки
     *         'subject'             => 'Telegram: Иван',     // необязательно
     *         'created_at'          => '2026-10-16 12:00:00',// необязательно
     *         'external_message_id' => '42',                 // идентификатор сообщения в канале
     *         'attachments'         => [                     // необязательно
     *             ['name' => 'photo.jpg', 'mime' => 'image/jpeg', 'content' => <сырые байты>],
     *         ],
     *     ]
     *
     * external_message_id передавать обязательно, если канал его даёт: по нему отсекается
     * повторная доставка. Мессенджер шлёт вебхук снова, пока не получит ответ, и без этого
     * одно сообщение клиента ляжет в переписку несколько раз. Номера сообщений у разных
     * ботов могут совпадать — Channels сам добавляет к нему номер подключения.
     *
     * Файлы драйвер скачивает сам и отдаёт сырыми байтами — Channels не знает, как
     * устроено хранилище конкретного мессенджера.
     *
     * Вернуть null, если в запросе нет сообщения (служебные уведомления канала).
     */
    public function receive(Request $request): ?array;

    /**
     * Отправка ответа сотрудника в канал.
     *
     * @param string $text        ответ уже без разметки
     * @param array  $attachments вложения ответа, объекты \App\Attachment;
     *                            содержимое читается методом getFileContents()
     *
     * @return bool false — доставить не удалось; Channels оставит об этом заметку в диалоге
     */
    public function send(Conversation $conversation, string $text, array $attachments = []): bool;
}
