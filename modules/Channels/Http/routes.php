<?php

// Вебхук намеренно вне группы web: он приходит снаружи, без сессии и без формы,
// поэтому проверка CSRF-токена к нему неприменима. Подлинность запроса проверяет
// сам драйвер методом verify() — секретом в адресе, подписью или списком адресов.
Route::group([
    'middleware' => ['api'],
    'prefix'     => 'channels',
    'namespace'  => 'Modules\Channels\Http\Controllers',
], function () {
    Route::post('/webhook/{key}', 'WebhookController@handle')->name('channels.webhook');
    Route::get('/webhook/{key}', 'WebhookController@handle');
});
