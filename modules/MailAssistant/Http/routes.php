<?php

Route::group([
    'middleware' => ['web', 'auth'],
    'prefix'     => 'mail-assistant',
    'namespace'  => 'Modules\MailAssistant\Http\Controllers',
], function () {
    Route::get('/', 'AssistantController@index')->name('mailassistant.index');
    Route::post('/ask', 'AssistantController@ask')->name('mailassistant.ask');

    // Окно помощника внизу страниц с ящиками: ответы в JSON, без перезагрузки страницы.
    Route::post('/dock/summary', 'DockController@summary')->name('mailassistant.dock.summary');
    Route::post('/dock/ask', 'DockController@ask')->name('mailassistant.dock.ask');
    Route::post('/dock/attention', 'DockController@attention')->name('mailassistant.dock.attention');
    Route::post('/dock/clear', 'DockController@clear')->name('mailassistant.dock.clear');

    // Настройки — только администраторам, проверка внутри контроллера.
    Route::get('/settings', 'SettingsController@show')->name('mailassistant.settings');
    Route::post('/settings', 'SettingsController@save')->name('mailassistant.settings.save');
    Route::post('/settings/test', 'SettingsController@test')->name('mailassistant.settings.test');
});
