<?php

// Рабочие страницы — для сотрудников с входом; права (администратор) проверяют контроллеры.
Route::group([
    'middleware' => ['web', 'auth'],
    'prefix'     => 'broadcasts',
    'namespace'  => 'Modules\Broadcasts\Http\Controllers',
], function () {
    Route::get('/', 'BroadcastsController@index')->name('broadcasts.index');
    Route::get('/create', 'BroadcastsController@create')->name('broadcasts.create');
    Route::post('/', 'BroadcastsController@store')->name('broadcasts.store');
    Route::get('/{id}', 'BroadcastsController@show')->where('id', '[0-9]+')->name('broadcasts.show');
    Route::get('/{id}/edit', 'BroadcastsController@edit')->where('id', '[0-9]+')->name('broadcasts.edit');
    Route::post('/{id}', 'BroadcastsController@update')->where('id', '[0-9]+')->name('broadcasts.update');
    Route::post('/{id}/test', 'BroadcastsController@test')->where('id', '[0-9]+')->name('broadcasts.test');
    Route::post('/{id}/start', 'BroadcastsController@start')->where('id', '[0-9]+')->name('broadcasts.start');
    Route::post('/{id}/pause', 'BroadcastsController@pause')->where('id', '[0-9]+')->name('broadcasts.pause');
    Route::post('/{id}/delete', 'BroadcastsController@destroy')->where('id', '[0-9]+')->name('broadcasts.destroy');
    Route::get('/{id}/image', 'BroadcastsController@image')->where('id', '[0-9]+')->name('broadcasts.image');
    Route::get('/{id}/files/{n}', 'BroadcastsController@file')->where(['id' => '[0-9]+', 'n' => '[0-9]+'])->name('broadcasts.file');
    Route::post('/images', 'BroadcastsController@uploadImage')->name('broadcasts.images');
    Route::get('/{id}/progress', 'BroadcastsController@progress')->where('id', '[0-9]+')->name('broadcasts.progress');

    Route::get('/lists', 'ListsController@index')->name('broadcasts.lists');
    Route::post('/lists', 'ListsController@store')->name('broadcasts.lists.store');
    Route::get('/lists/{id}', 'ListsController@show')->where('id', '[0-9]+')->name('broadcasts.lists.show');
    Route::post('/lists/{id}/rename', 'ListsController@rename')->where('id', '[0-9]+')->name('broadcasts.lists.rename');
    Route::post('/lists/{id}/add', 'ListsController@add')->where('id', '[0-9]+')->name('broadcasts.lists.add');
    Route::post('/lists/{id}/import', 'ListsController@import')->where('id', '[0-9]+')->name('broadcasts.lists.import');
    Route::post('/lists/{id}/delete', 'ListsController@destroy')->where('id', '[0-9]+')->name('broadcasts.lists.destroy');
    Route::post('/lists/{id}/contacts/{contact}/delete', 'ListsController@removeContact')
        ->where(['id' => '[0-9]+', 'contact' => '[0-9]+'])->name('broadcasts.contacts.destroy');
});

// Отписка — по ссылке из письма, без входа. Нажатие подтверждается кнопкой: иначе
// почтовые сканеры, открывающие ссылки для проверки, отписывали бы людей сами.
// POST без проверки CSRF — так требует стандарт отписки в один клик (RFC 8058).
Route::group([
    'middleware' => ['open', 'throttle:30,1'],
    'prefix'     => 'broadcasts',
    'namespace'  => 'Modules\Broadcasts\Http\Controllers',
], function () {
    Route::get('/u/{token}', 'UnsubscribeController@show')->where('token', '[a-f0-9]{24}')->name('broadcasts.unsubscribe');
    Route::post('/u/{token}', 'UnsubscribeController@confirm')->where('token', '[a-f0-9]{24}');
});
