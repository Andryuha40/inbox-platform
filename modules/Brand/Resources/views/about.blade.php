{{--
    Вкладка «Управление → Настройки → О программе».

    Сюда перенесены сведения о программе из подвала. Лицензия ядра (GNU AGPL v3) требует,
    чтобы копирайт, отказ от гарантий и ссылка на лицензию оставались доступны в интерфейсе,
    — поэтому вкладку не удалять, пока модуль Brand подменяет подпись в подвале.

    Каждое значение выводится строкой: на PHP 8.5 {{ null }} роняет страницу в 500.
--}}
@php
    use Modules\Brand\Services\Branding;

    $company = Branding::company();
    $version = (string) (config('app.version') ?? '');

    // Установленные надстройки — всё, что лежит в модулях сверх ядра.
    $modules = [];
    try {
        foreach (\Module::all() as $module) {
            $modules[] = [
                'name'        => (string) $module->getName(),
                'version'     => (string) $module->get('version', ''),
                'description' => (string) $module->get('description', ''),
                // В версии nwidart из ядра 1.8 метод называется enabled(), а не isEnabled().
                'enabled'     => method_exists($module, 'enabled') ? (bool) $module->enabled() : true,
            ];
        }
        usort($modules, function ($a, $b) { return strcmp($a['name'], $b['name']); });
    } catch (\Throwable $e) {
        // Список надстроек не должен ронять вкладку, но и молча пропадать не должен.
        \Log::error('[brand] список модулей на вкладке «О программе»: '.$e->getMessage());
        $modules = [];
    }
@endphp

<div class="brand-about">
    <p class="brand-about-lead">
        Система {{ $company }} работает на FreeScout — программе с открытым исходным кодом.
    </p>

    <table class="table brand-about-table">
        <tbody>
            <tr>
                <th>Программа</th>
                <td>
                    <a href="https://freescout.net" target="_blank" rel="noopener noreferrer">FreeScout</a>
                    — хелпдеск с открытым кодом и общий почтовый ящик
                </td>
            </tr>
            <tr>
                <th>Версия</th>
                <td>
                    {{ $version }}
                    <span class="brand-about-sep">·</span>
                    <a href="{{ route('system') }}">Состояние системы</a>
                </td>
            </tr>
            <tr>
                <th>Авторские права</th>
                <td>© 2018–{{ date('Y') }} FreeScout</td>
            </tr>
            <tr>
                <th>Лицензия</th>
                <td>
                    <a href="https://www.gnu.org/licenses/agpl-3.0.html" target="_blank" rel="noopener noreferrer">GNU Affero General Public License, версия 3</a>.
                    Программа распространяется без каких-либо гарантий.
                </td>
            </tr>
            <tr>
                <th>Исходный код</th>
                <td>
                    <a href="https://github.com/freescout-help-desk/freescout" target="_blank" rel="noopener noreferrer">github.com/freescout-help-desk/freescout</a>
                </td>
            </tr>
            @if (count($modules))
                <tr>
                    <th>Надстройки</th>
                    <td>
                        <ul class="brand-about-modules">
                            @foreach ($modules as $m)
                                <li>
                                    <strong>{{ $m['name'] }}</strong>
                                    @if ($m['version'] !== '')<span class="text-help">{{ $m['version'] }}</span>@endif
                                    @if (!$m['enabled'])<span class="text-help">(выключен)</span>@endif
                                    @if ($m['description'] !== '')<br><span class="text-help">{{ $m['description'] }}</span>@endif
                                </li>
                            @endforeach
                        </ul>
                    </td>
                </tr>
            @endif
        </tbody>
    </table>
</div>
