<?php

Route::group([
    'middleware' => ['web', 'auth'],
    'prefix'     => 'telegram',
    'namespace'  => 'Modules\Telegram\Http\Controllers',
], function () {
    // Форма живёт во вкладке настроек ядра, приём — здесь. Права проверяет контроллер.
    Route::post('/settings', 'TelegramController@save')->name('telegram.settings.save');
    Route::post('/connect', 'TelegramController@connect')->name('telegram.connect');
    Route::post('/disconnect', 'TelegramController@disconnect')->name('telegram.disconnect');
});
