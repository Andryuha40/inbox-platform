<?php

// Вебхук намеренно вне группы web: он приходит снаружи, без сессии и без формы,
// поэтому проверка CSRF-токена к нему неприменима. Подлинность запроса проверяет
// сам драйвер методом verify() — секретом в адресе, подписью или списком адресов.
//
// «open» — штатная группа ядра для публичных точек: без сессии и без CSRF.
// Группы «api» в этом ядре нет вовсе, и с ней вебхук отвечал 500 на любой запрос.
// throttle — чтобы перебор ключей и шквал повторов от мессенджера не нагружали базу.
Route::group([
    'middleware' => ['open', 'throttle:120,1'],
    'prefix'     => 'channels',
    'namespace'  => 'Modules\Channels\Http\Controllers',
], function () {
    Route::post('/webhook/{key}', 'WebhookController@handle')->name('channels.webhook');
    Route::get('/webhook/{key}', 'WebhookController@handle');
});
