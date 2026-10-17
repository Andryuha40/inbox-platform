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
    Route::post('/webhook/{key}/{account?}', 'WebhookController@handle')->where('account', '[0-9]+')->name('channels.webhook');
    Route::get('/webhook/{key}/{account?}', 'WebhookController@handle')->where('account', '[0-9]+');
});

// Раздел «Мессенджеры» — для сотрудников, с входом и проверкой CSRF, как всё в ядре.
Route::group([
    'middleware' => ['web', 'auth'],
    'prefix'     => 'messengers',
    'namespace'  => 'Modules\Channels\Http\Controllers',
], function () {
    Route::get('/', 'MessengerController@index')->name('channels.messenger');
    Route::get('/poll', 'MessengerController@poll')->name('channels.messenger.poll');
    // Боты и другие подключения. Права (только администратор) проверяет контроллер.
    Route::get('/accounts/drivers', 'AccountsController@drivers')->name('channels.accounts.drivers');
    Route::post('/accounts', 'AccountsController@store')->name('channels.accounts.store');
    Route::post('/accounts/{id}/disable', 'AccountsController@disable')->where('id', '[0-9]+')->name('channels.accounts.disable');
    Route::post('/accounts/{id}/enable', 'AccountsController@enable')->where('id', '[0-9]+')->name('channels.accounts.enable');
    Route::post('/start', 'MessengerController@start')->name('channels.messenger.start');
    Route::get('/{id}', 'MessengerController@index')->where('id', '[0-9]+')->name('channels.messenger.chat');
    Route::post('/{id}/send', 'MessengerController@send')->where('id', '[0-9]+')->name('channels.messenger.send');
    Route::get('/{id}/card', 'MessengerController@card')->where('id', '[0-9]+')->name('channels.messenger.card');
    Route::post('/{id}/status', 'MessengerController@status')->where('id', '[0-9]+')->name('channels.messenger.status');
});
