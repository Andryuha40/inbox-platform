<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CreateTaskboardTables extends Migration
{
    public function up()
    {
        Schema::create('kanban_columns', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name', 100);
            $table->unsignedInteger('position')->default(0);
            // Перенос задачи в такую колонку отмечает её выполненной.
            $table->boolean('is_done')->default(false);
            $table->timestamps();
        });

        Schema::create('kanban_tasks', function (Blueprint $table) {
            $table->increments('id');
            $table->string('title', 255);
            $table->text('description')->nullable();
            $table->unsignedInteger('column_id')->index();
            $table->unsignedInteger('position')->default(0);
            $table->unsignedInteger('assignee_id')->nullable()->index();
            $table->date('due_date')->nullable();
            // Задача из переписки помнит свой диалог; права на неё — как на ящик этого диалога.
            $table->unsignedInteger('conversation_id')->nullable()->index();
            $table->string('source', 16)->default('manual');   // manual | conversation
            $table->unsignedInteger('created_by')->nullable();
            $table->timestamp('done_at')->nullable();
            $table->timestamps();
        });

        $now = now();
        DB::table('kanban_columns')->insert([
            ['name' => 'Новые',       'position' => 1, 'is_done' => false, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'В работе',    'position' => 2, 'is_done' => false, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'Ждём ответа', 'position' => 3, 'is_done' => false, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'Готово',      'position' => 4, 'is_done' => true,  'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down()
    {
        Schema::dropIfExists('kanban_tasks');
        Schema::dropIfExists('kanban_columns');
    }
}
