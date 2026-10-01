<?php

namespace Modules\Brand\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\Brand\Services\Branding;

/**
 * Фирменный вид системы: логотипы, цвета, название, подпись в подвале.
 *
 * Ядро хелпдеска не правится — только его штатные фильтры. Поэтому обновление ядра
 * оформление не затирает, а выключение модуля возвращает стандартный вид.
 *
 * Все значения берутся из настроек («Управление → Настройки → Оформление»), в коде
 * их нет: одна и та же сборка разворачивается любому заказчику.
 */
class BrandServiceProvider extends ServiceProvider
{
    const ALIAS = 'brand';

    /** Вкладки в «Управление → Настройки». */
    const SECTION_BRAND = 'brand';
    const SECTION_ABOUT = 'brand-about';

    protected $defer = false;

    public function boot()
    {
        $this->loadViewsFrom(__DIR__.'/../Resources/views', self::ALIAS);
        $this->registerHooks();
    }

    public function register()
    {
    }

    private function registerHooks()
    {
        // Файл стилей подключается последним — так он перекрывает стили ядра и других модулей.
        \Eventy::addFilter('stylesheets', function ($styles) {
            $styles[] = '/modules/'.self::ALIAS.'/css/brand.css';

            return $styles;
        }, 30, 1);

        // Цвета отдаются отдельным блоком, а не файлом: собранный файл стилей кэшируется,
        // и смена цвета в настройках доходила бы до страниц с задержкой.
        \Eventy::addAction('layout.head', function () {
            echo '<style>'.Branding::cssVariables().'</style>';
        }, 30, 1);

        \Eventy::addFilter('layout.header_logo', function ($url) {
            return Branding::image('logo_navbar');
        }, 30, 1);
        \Eventy::addFilter('login.banner', function ($url) {
            return Branding::image('logo_login');
        }, 30, 1);
        \Eventy::addFilter('layout.favicon', function ($url) {
            return Branding::image('favicon');
        }, 30, 1);

        // Название во вкладке браузера: «Панель управления — <название>».
        \Eventy::addFilter('layout.title.name', function ($name) {
            return Branding::company();
        }, 30, 1);

        // Подвал: вместо копирайта ядра — подпись компании. Ядро выводит этот текст
        // без экранирования, поэтому экранируем сами.
        \Eventy::addFilter('footer.text', function ($text) {
            return e(Branding::footerText());
        }, 30, 1);

        // Вкладки настроек: оформление и обязательные сведения о программе.
        \Eventy::addFilter('settings.sections', function ($sections) {
            $sections[self::SECTION_BRAND] = ['title' => 'Оформление', 'icon' => 'eye-open', 'order' => 900];
            $sections[self::SECTION_ABOUT] = ['title' => 'О программе', 'icon' => 'info-sign', 'order' => 1000];

            return $sections;
        }, 30, 1);

        // У вкладок нет полей в понимании ядра (форму рисуем свою), но на раздел
        // с пустым набором настроек ядро отвечает 404 — поэтому отдаём заглушку.
        \Eventy::addFilter('settings.section_settings', function ($settings, $section) {
            return in_array($section, [self::SECTION_BRAND, self::SECTION_ABOUT], true)
                ? ['brand_section' => '1']
                : $settings;
        }, 30, 2);

        \Eventy::addFilter('settings.view', function ($view, $section) {
            if ($section === self::SECTION_BRAND) {
                return self::ALIAS.'::settings';
            }
            if ($section === self::SECTION_ABOUT) {
                return self::ALIAS.'::about';
            }

            return $view;
        }, 30, 2);
    }
}
