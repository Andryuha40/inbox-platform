<?php

namespace Modules\MailAssistant\Services;

use App\Conversation;

/**
 * Подпись канала для людей и для модели.
 *
 * Мессенджеры приходят обычными диалогами FreeScout: у диалога заполнены type и channel,
 * а человеческое название канала подставляет модуль мессенджеров через фильтр
 * channel.name. Поэтому помощник работает со всеми каналами без отдельного кода под каждый.
 */
class Channels
{
    public static function label($type, $channel): string
    {
        if ($channel !== null && $channel !== '') {
            $name = trim((string) Conversation::channelCodeToName($channel));

            return $name !== '' ? $name : 'канал '.$channel;
        }
        switch ((int) $type) {
            case Conversation::TYPE_EMAIL:
                return 'почта';
            case Conversation::TYPE_PHONE:
                return 'телефон';
            case Conversation::TYPE_CHAT:
                return 'чат';
            default:
                return 'другой канал';
        }
    }
}
