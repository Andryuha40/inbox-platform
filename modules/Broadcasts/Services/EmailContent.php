<?php

namespace Modules\Broadcasts\Services;

/**
 * Письмо рассылки: из редактора (картинки, ссылки, кнопки, таблицы) или готовым HTML
 * целиком — и то, как оно собирается для получателя.
 *
 * Картинки письма лежат в публичной папке сайта (storage/app/public/broadcasts) и в письме
 * идут ссылкой: почтовые программы не показывают картинки, вставленные в текст как данные
 * (data:…), а вложением каждая картинка утяжеляла бы каждое письмо рассылки.
 */
class EmailContent
{
    const FORMAT_TEXT = 'text';
    const FORMAT_HTML = 'html';
    const FORMAT_RAW = 'raw';

    /** Картинка в письме — не больше: письма с тяжёлыми картинками открываются медленно. */
    const MAX_IMAGE_BYTES = 5 * 1024 * 1024;

    const IMAGE_TYPES = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
                         'gif' => 'image/gif', 'webp' => 'image/webp'];

    /** Сохранить картинку письма и вернуть её постоянный адрес. */
    public static function storeImage(string $content, string $ext): string
    {
        $ext = strtolower($ext) === 'jpeg' ? 'jpg' : strtolower($ext);
        if (!isset(self::IMAGE_TYPES[$ext])) {
            throw new \RuntimeException('Картинка — JPG, PNG, GIF или WEBP.');
        }
        if (strlen($content) > self::MAX_IMAGE_BYTES) {
            throw new \RuntimeException('Картинка больше 5 МБ — уменьшите её: тяжёлое письмо долго открывается.');
        }
        $dir = storage_path('app/public/broadcasts');
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        // Имя не угадать: картинки черновиков не должны находиться перебором адресов.
        $name = bin2hex(random_bytes(12)).'.'.$ext;
        file_put_contents($dir.'/'.$name, $content);

        return rtrim((string) config('app.url'), '/').'/storage/broadcasts/'.$name;
    }

    /**
     * Картинки, вставленные в редактор как данные (data:image/…;base64), — в файлы со ссылкой.
     * Так бывает, когда картинку вставляют из буфера обмена или из другого письма.
     */
    public static function inlineDataImages(string $html): string
    {
        return (string) preg_replace_callback(
            '~(<img\b[^>]*?\bsrc\s*=\s*)(["\'])data:image/(png|jpe?g|gif|webp);base64,([A-Za-z0-9+/=\s]+)\2~i',
            function ($m) {
                $content = base64_decode(preg_replace('/\s+/', '', $m[4]), true);
                if ($content === false || $content === '') {
                    return $m[0];
                }
                try {
                    return $m[1].$m[2].e(self::storeImage($content, $m[3])).$m[2];
                } catch (\RuntimeException $e) {
                    return $m[0];
                }
            },
            $html
        );
    }

    /** Убрать то, чему в письме не место: скрипты и формы почтовые программы всё равно вырежут. */
    public static function clean(string $html): string
    {
        $html = preg_replace('~<(script|iframe|object|embed|form)\b[^>]*>.*?</\1\s*>~is', '', $html) ?? $html;
        $html = preg_replace('~<(script|iframe|object|embed|form|input|button)\b[^>]*>~i', '', $html) ?? $html;
        // Обработчики событий (onclick=…) — та же история.
        return preg_replace('~\s+on[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)~i', '', $html) ?? $html;
    }

    /**
     * Письмо целиком, как его увидит получатель.
     *
     * @param string $body        текст после подстановок: простой текст, кусок HTML из редактора
     *                            или готовый HTML-документ
     * @param string $unsubscribe ссылка «Отписаться»; пусто — без подвала
     */
    public static function document(string $format, string $body, string $unsubscribe, string $sender): string
    {
        $footer = $unsubscribe !== ''
            ? '<p style="max-width:600px;margin:14px auto 0;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:1.5;color:#8a96a0;text-align:center;">'
                .'Вы получили это письмо от «'.e($sender).'». '
                .'<a href="'.e($unsubscribe).'" style="color:#8a96a0;">Отписаться от рассылки</a></p>'
            : '';

        if ($format === self::FORMAT_RAW) {
            // Готовый HTML — как есть; отписку ставим в конец тела. Без неё письмо
            // рассылки нарушает правила почтовых служб и чаще уходит в спам.
            if ($footer !== '' && stripos($body, '</body>') !== false) {
                return (string) preg_replace('~</body>~i', $footer.'</body>', $body, 1);
            }
            if (stripos($body, '<html') === false) {
                return view('broadcasts::emails.broadcast', ['body' => $body, 'footer' => $footer, 'plainWrap' => true])->render();
            }

            return $body.$footer;
        }

        $html = $format === self::FORMAT_HTML ? $body : Placeholders::textToHtml($body);

        return view('broadcasts::emails.broadcast', ['body' => $html, 'footer' => $footer, 'plainWrap' => false])->render();
    }

    /** Текстовая часть письма — для программ, которые не показывают HTML, и для спам-фильтров. */
    public static function plain(string $format, string $body, string $unsubscribe): string
    {
        $text = $format === self::FORMAT_TEXT ? $body : \Helper::htmlToText($body);

        return trim($text).($unsubscribe !== '' ? "\n\n—\nОтписаться от рассылки: ".$unsubscribe : '');
    }

    /** Вложения рассылки: [['path', 'name', 'mime', 'size'], ...] */
    public static function files($broadcast): array
    {
        $files = json_decode((string) ($broadcast->email_files ?? ''), true);

        return is_array($files) ? array_values(array_filter($files, function ($f) {
            return !empty($f['path']) && is_file(storage_path('app/'.$f['path']));
        })) : [];
    }
}
