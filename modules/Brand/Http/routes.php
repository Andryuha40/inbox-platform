<?php

Route::group([
    'middleware' => ['web', 'auth'],
    'prefix'     => 'brand',
    'namespace'  => 'Modules\Brand\Http\Controllers',
], function () {
    // Форма живёт во вкладке настроек ядра, а приём — здесь: ядро не умеет
    // принимать файлы в своих настройках. Права проверяются в контроллере.
    Route::post('/settings', 'BrandController@save')->name('brand.settings.save');
    Route::post('/settings/reset', 'BrandController@reset')->name('brand.settings.reset');
});
