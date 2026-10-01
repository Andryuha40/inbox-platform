<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * История переписки с помощником: то, что сотрудник видит в панели после перезагрузки
 * страницы и на другом компьютере.
 *
 * В отличие от mailassistant_calls (журнал обращений к модели, без текстов) здесь тексты
 * нужны по смыслу — иначе показывать нечего. Хранится только то, что помощник уже показал
 * этому же сотруднику на экране: его вопрос и ответ. Ключи и письма целиком сюда не попадают.
 * Записи привязаны к пользователю: чужую историю никто не видит.
 */
class CreateMailassistantMessages extends Migration
{
    public function up()
    {
        Schema::create('mailassistant_messages', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('user_id')->index();
            $table->unsignedInteger('mailbox_id')->nullable();
            $table->string('prompt', 1000);            // вопрос человека или название кнопки
            $table->string('title', 300)->nullable();  // заголовок ответа
            $table->string('note', 500)->nullable();   // строка «искал: …»
            $table->mediumText('html')->nullable();    // готовый ответ, собран на сервере
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down()
    {
        Schema::dropIfExists('mailassistant_messages');
    }
}
