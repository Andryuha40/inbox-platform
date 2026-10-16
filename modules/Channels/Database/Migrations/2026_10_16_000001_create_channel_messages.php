<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Какие сообщения канала уже приняты.
 *
 * Мессенджеры повторяют вебхук, пока не получат ответ: сеть моргнула, ответ не дошёл —
 * и то же сообщение приходит снова. Без этой таблицы в переписке появляются дубли,
 * а клиенту кажется, что его не услышали с первого раза.
 *
 * Храним только идентификатор сообщения в канале — ни текста, ни вложений.
 */
class CreateChannelMessages extends Migration
{
    public function up()
    {
        Schema::create('channel_messages', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('channel');
            // Идентификаторы у каналов разного вида: число у Telegram, строка у других.
            $table->string('external_id', 191);
            $table->unsignedInteger('thread_id')->nullable();
            $table->unsignedInteger('conversation_id')->nullable();
            $table->timestamp('created_at')->nullable()->index();

            // Пара «канал + сообщение» уникальна: повтор просто не вставится.
            $table->unique(['channel', 'external_id']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('channel_messages');
    }
}
