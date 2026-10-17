<?php

namespace Modules\Broadcasts\Services;

/**
 * Подстановки в текст рассылки:
 *
 *     {имя}             — имя получателя; если имени нет, исчезает вместе с запятой перед ним:
 *                         «Здравствуйте, {имя}!» → «Здравствуйте!»
 *     {ссылка_на_бота}  — личная ссылка на бота: человек нажимает «Запустить», и бот может
 *                         ему писать (так приглашают в Telegram тех, кто боту не писал)
 */
class Placeholders
{
    const NAME = '{имя}';
    const BOT_LINK = '{ссылка_на_бота}';

    public static function forContact($contact, $account): array
    {
        $name = $contact ? trim((string) $contact->name) : '';

        return [
            'name'    => $name,
            'botLink' => $contact ? Contacts::inviteLink($contact, $account) : '',
        ];
    }

    public static function apply(string $text, array $vars, bool $html): string
    {
        $name = (string) ($vars['name'] ?? '');
        if ($name === '') {
            // «Здравствуйте, {имя}!» без имени — «Здравствуйте!», а не «Здравствуйте, !».
            $text = preg_replace('/,?\s*\{имя\}/u', '', $text) ?? $text;
        } else {
            $text = str_replace(self::NAME, $html ? e($name) : $name, $text);
        }
        $link = (string) ($vars['botLink'] ?? '');

        return str_replace(self::BOT_LINK, $link !== '' ? $link : '', $text);
    }

    /**
     * Подстановки в письмо с оформлением (HTML). Имя экранируется, а {ссылка_на_бота}
     * работает и как текст (станет ссылкой), и как адрес ссылки или кнопки: редактор
     * кодирует фигурные скобки и кириллицу в адресе и может приписать к нему http://.
     */
    public static function applyHtml(string $html, array $vars): string
    {
        $link = (string) ($vars['botLink'] ?? '');
        $html = (string) preg_replace_callback('~(\bhref\s*=\s*)(["\'])(.*?)\2~is', function ($m) use ($link) {
            $url = rawurldecode(html_entity_decode($m[3], ENT_QUOTES, 'UTF-8'));
            if (mb_strpos($url, self::BOT_LINK) === false) {
                return $m[0];
            }

            return $m[1].$m[2].e($link !== '' ? $link : '#').$m[2];
        }, $html);

        $name = (string) ($vars['name'] ?? '');
        if ($name === '') {
            $html = preg_replace('/,?(?:\s|&nbsp;)*\{имя\}/u', '', $html) ?? $html;
        } else {
            $html = str_replace(self::NAME, e($name), $html);
        }

        return str_replace(self::BOT_LINK, $link !== '' ? '<a href="'.e($link).'">'.e($link).'</a>' : '', $html);
    }

    public static function unsubscribeUrl($contact): string
    {
        return route('broadcasts.unsubscribe', ['token' => $contact->token]);
    }

    /** Простой текст письма — в HTML: абзацы, переносы строк и ссылки. */
    public static function textToHtml(string $text): string
    {
        $html = '';
        foreach (preg_split('/\n\s*\n/u', trim(str_replace("\r", '', $text))) as $para) {
            $p = e($para);
            $p = preg_replace('~(https?://[^\s<]+[^\s<.,;:!?)\]»"\'])~u', '<a href="$1" style="color:#2f5d8c">$1</a>', $p) ?? $p;
            $html .= '<p style="margin:0 0 14px">'.nl2br($p, false).'</p>';
        }

        return $html;
    }
}
