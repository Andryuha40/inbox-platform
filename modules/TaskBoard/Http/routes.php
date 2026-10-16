<?php

Route::group([
    'middleware' => ['web', 'auth'],
    'prefix'     => 'tasks',
    'namespace'  => 'Modules\TaskBoard\Http\Controllers',
], function () {
    Route::get('/', 'TaskBoardController@index')->name('taskboard.index');
    Route::get('/create', 'TaskBoardController@create')->name('taskboard.create');
    // Окно «Задача» в разделе «Мессенджеры»: заготовка и сохранение без ухода из чата.
    Route::get('/quick', 'TaskBoardController@quick')->name('taskboard.quick');
    Route::post('/quick', 'TaskBoardController@quickStore')->name('taskboard.quick.store');
    Route::post('/', 'TaskBoardController@store')->name('taskboard.store');
    Route::get('/{id}/edit', 'TaskBoardController@edit')->where('id', '[0-9]+')->name('taskboard.edit');
    Route::post('/{id}', 'TaskBoardController@update')->where('id', '[0-9]+')->name('taskboard.update');
    Route::post('/{id}/delete', 'TaskBoardController@destroy')->where('id', '[0-9]+')->name('taskboard.destroy');
    // Перенос карточки мышью: ответ в JSON, доска не перезагружается.
    Route::post('/{id}/move', 'TaskBoardController@move')->where('id', '[0-9]+')->name('taskboard.move');
});
