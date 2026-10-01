<?php

namespace Modules\Channels\Contracts;

use App\Conversation;
use Illuminate\Http\Request;

/**
 * Договор для драйвера канала — мессенджера, формы на сайте, чего угодно,
 * откуда приходят сообщения не по почте.
 *
 * Драйвер живёт отдельным модулем и объявляет себя так:
 *
 *     \Eventy::addFilter('channels.drivers', function ($drivers) {
 *         $drivers[] = \Modules\Telegram\TelegramDriver::class;
 *         return $drivers;
 *     }, 20, 1);
 *
 * Входящие: внешний сервис стучится на /channels/webhook/{key}, модуль Channels
 * проверяет подпись через verify(), разбирает запрос через receive() и кладёт
 * разобранное сообщение в переписку (Services\Intake).
 *
 * Исходящие: когда сотрудник отвечает в диалоге-чате, ядро поднимает действие
 * chat_conversation.send_reply. Драйвер подписывается на него и вызывает свой send().
 * Подписку делает сам драйвер — Channels не навязывает порядок доставки.
 */
interface ChannelDriver
{
    /**
     * Код канала — целое число, которым ядро помечает диалоги и клиентов.
     * Берите от 100 и выше: меньшие заняты каналами самого ядра и покупными модулями.
     */
    public static function code(): int;

    /** Короткий ключ латиницей: он попадает в адрес вебхука /channels/webhook/{key}. */
    public static function key(): string;

    /** Название для интерфейса: «Telegram», «WhatsApp». */
    public static function title(): string;

    /** Настроен ли драйвер (есть токен, выбран ящик). От этого зависит отметка в настройках. */
    public function isConfigured(): bool;

    /** В какой ящик складывать входящие сообщения этого канала. */
    public function mailboxId(): ?int;

    /**
     * Проверка подлинности запроса: секрет в адресе, подпись заголовком, список адресов.
     * Вернуть false — и запрос будет отклонён с кодом 403, в переписку он не попадёт.
     * Без этой проверки вебхук открыт всему интернету.
     */
    public function verify(Request $request): bool;

    /**
     * Разбор входящего запроса в простое сообщение:
     *
     *     [
     *         'external_id' => '123456789',     // кто написал, в терминах канала
     *         'name'        => 'Иван',          // как показывать клиента
     *         'text'        => 'Здравствуйте',  // текст без разметки
     *         'subject'     => 'Telegram: Иван',// необязательно
     *         'created_at'  => '2026-10-01 12:00:00', // необязательно
     *     ]
     *
     * Вернуть null, если в запросе нет сообщения (служебные уведомления канала).
     */
    public function receive(Request $request): ?array;

    /**
     * Отправка ответа сотрудника в канал. Вернуть false, если доставить не удалось, —
     * драйвер сам решает, писать ли в диалог заметку о неудаче.
     */
    public function send(Conversation $conversation, string $text): bool;
}
