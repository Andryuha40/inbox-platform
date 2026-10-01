<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateMailassistantTables extends Migration
{
    public function up()
    {
        // Результат разбора одного входящего письма. Само письмо не меняется —
        // так требует спецификация (Приложение B).
        Schema::create('mailassistant_annotations', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('thread_id')->unique();
            $table->unsignedInteger('conversation_id')->index();
            $table->unsignedInteger('mailbox_id')->index();
            $table->string('status', 16);                  // ok | failed
            $table->text('summary')->nullable();            // суть одной фразой
            $table->text('facts')->nullable();              // JSON: даты, суммы, номера, просьба
            $table->boolean('attention')->default(false);   // «стоит открыть» — подсказка, не решение
            $table->string('attention_reason', 500)->nullable();
            $table->string('error', 500)->nullable();
            $table->string('model', 191)->nullable();
            $table->string('prompt_version', 32)->nullable();
            $table->timestamp('mail_date')->nullable()->index();
            $table->timestamps();
        });

        // Кто и когда открыл диалог. FreeScout этого не хранит: его read_by_user
        // открытием диалога не выставляется.
        Schema::create('mailassistant_reads', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('conversation_id')->index();
            $table->timestamp('read_at')->nullable();
            $table->unique(['user_id', 'conversation_id']);
        });

        // Журнал обращений к модели: кто, зачем, какой моделью, сколько токенов,
        // чем кончилось. Тексты писем и ключи сюда не пишутся.
        Schema::create('mailassistant_calls', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('user_id')->nullable();
            $table->string('purpose', 32);                  // annotate | summary | ask_parse | ask_answer | test
            $table->string('provider', 32)->nullable();
            $table->string('model', 191)->nullable();
            $table->string('prompt_version', 32)->nullable();
            $table->unsignedInteger('prompt_tokens')->default(0);
            $table->unsignedInteger('completion_tokens')->default(0);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->string('status', 16);                   // ok | error
            $table->string('error', 500)->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down()
    {
        Schema::dropIfExists('mailassistant_calls');
        Schema::dropIfExists('mailassistant_reads');
        Schema::dropIfExists('mailassistant_annotations');
    }
}
