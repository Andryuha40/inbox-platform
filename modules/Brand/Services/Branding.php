<?php

namespace Modules\Brand\Services;

use App\Option;

/**
 * Фирменный вид: название, цвета и картинки.
 *
 * Всё хранится в настройках приложения, а не в коде, — поэтому одна и та же сборка
 * разворачивается любому заказчику, а оформление меняется в интерфейсе без правки файлов
 * и перезапуска. Значения по умолчанию нейтральные: серо-синий, без упоминания компаний.
 */
class Branding
{
    const PREFIX = 'brand.';

    /** Куда кладутся загруженные картинки — внутри Public модуля, отдаётся как /modules/brand/... */
    const UPLOAD_DIR = 'img/custom';

    const DEFAULTS = [
        'company'      => 'Inbox',
        'color_header' => '#1f2933',   // полоса меню
        'color_accent' => '#3f6ea8',   // кнопки и выделение
        'color_link'   => '#2f5d8c',   // ссылки и текстовые кнопки
        'footer_text'  => '',          // пусто — в подвале будет просто название
        'logo_navbar'  => '',          // пусто — встроенный нейтральный знак
        'logo_login'   => '',
        'favicon'      => '',
    ];

    /** Поля-картинки: грузятся файлом, хранится имя файла внутри UPLOAD_DIR. */
    const IMAGE_FIELDS = ['logo_navbar', 'logo_login', 'favicon'];

    /** Поля-цвета: проверяются как #rrggbb. */
    const COLOR_FIELDS = ['color_header', 'color_accent', 'color_link'];

    public static function fields(): array
    {
        return array_keys(self::DEFAULTS);
    }

    public static function get(string $field): string
    {
        $value = (string) Option::get(self::PREFIX.$field, self::DEFAULTS[$field] ?? '');

        return $value !== '' ? $value : (string) (self::DEFAULTS[$field] ?? '');
    }

    public static function set(string $field, string $value): void
    {
        Option::set(self::PREFIX.$field, $value);
    }

    public static function all(): array
    {
        $values = [];
        foreach (self::fields() as $f) {
            $values[$f] = self::get($f);
        }

        return $values;
    }

    /** Название компании: своё из оформления, иначе общее из настроек приложения. */
    public static function company(): string
    {
        $own = trim(self::get('company'));
        if ($own !== '') {
            return $own;
        }
        $common = trim((string) Option::get('company_name', ''));

        return $common !== '' ? $common : self::DEFAULTS['company'];
    }

    public static function footerText(): string
    {
        $own = trim(self::get('footer_text'));

        return $own !== '' ? $own : self::company();
    }

    public static function isColor(string $value): bool
    {
        return (bool) preg_match('/^#[0-9a-fA-F]{6}$/', $value);
    }

    public static function modulePath(string $relative = ''): string
    {
        return rtrim(dirname(__DIR__).'/'.ltrim($relative, '/'), '/');
    }

    /**
     * Адрес картинки: загруженной или встроенной.
     *
     * К адресу добавляется метка версии — браузеры держат логотипы и значки в кэше
     * сутками, и без неё сотрудники ещё долго видели бы прежний знак.
     */
    public static function image(string $field): string
    {
        $file = trim(self::get($field));
        $path = $file !== '' && self::uploadExists($file)
            ? self::UPLOAD_DIR.'/'.$file
            : self::fallback($field);

        return asset('modules/brand/'.$path).'?v='.self::version();
    }

    private static function fallback(string $field): string
    {
        return [
            'favicon'     => 'img/favicon-default.svg',
            'logo_navbar' => 'img/logo-light.svg',   // светлый знак на тёмной полосе
            'logo_login'  => 'img/logo-dark.svg',    // тёмный знак на белой странице входа
        ][$field] ?? 'img/logo-dark.svg';
    }

    public static function uploadExists(string $file): bool
    {
        return $file !== '' && is_file(self::modulePath('Public/'.self::UPLOAD_DIR.'/'.$file));
    }

    /** Метка версии картинок — меняется при каждой загрузке файла. */
    public static function version(): string
    {
        return (string) (int) Option::get(self::PREFIX.'asset_version', 1);
    }

    public static function bumpVersion(): void
    {
        Option::set(self::PREFIX.'asset_version', (int) self::version() + 1);
    }

    /**
     * Переменные для стилей. Отдаются отдельным блоком в <head>, а не файлом:
     * собранный файл стилей кэшируется и минифицируется, и цвет из настроек
     * попадал бы на страницу с задержкой до следующей пересборки.
     */
    public static function cssVariables(): string
    {
        $header = self::get('color_header');
        $accent = self::get('color_accent');
        $link = self::get('color_link');

        return ':root{'
            .'--brand-header:'.$header.';'
            .'--brand-header-hover:'.self::shift($header, 18).';'
            .'--brand-accent:'.$accent.';'
            .'--brand-accent-dark:'.self::shift($accent, -22).';'
            .'--brand-accent-soft:'.self::shift($accent, 150).';'
            .'--brand-link:'.$link.';'
            .'--brand-link-dark:'.self::shift($link, -28).';'
            .'}';
    }

    /** Осветление (+) или затемнение (−) цвета: нужны оттенки для наведения и фонов. */
    public static function shift(string $hex, int $delta): string
    {
        if (!self::isColor($hex)) {
            return $hex;
        }
        $out = '#';
        for ($i = 1; $i < 7; $i += 2) {
            $part = hexdec(substr($hex, $i, 2)) + $delta;
            $out .= str_pad(dechex(max(0, min(255, $part))), 2, '0', STR_PAD_LEFT);
        }

        return $out;
    }
}
