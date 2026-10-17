<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Рассылки: списки получателей, отписки, сами рассылки и отправка каждому.
 */
class CreateBroadcastsTables extends Migration
{
    public function up()
    {
        Schema::create('broadcast_lists', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name', 191);
            $table->unsignedInteger('created_by')->nullable();
            $table->timestamps();
        });

        // Получатель в списке. Почта и Telegram — независимо: у кого-то есть только одно.
        // token — личный: ссылка «отписаться» и ссылка-приглашение в бота.
        Schema::create('broadcast_contacts', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('list_id')->index();
            $table->string('name', 191)->nullable();
            $table->string('email', 191)->nullable();
            $table->string('tg_username', 191)->nullable();
            // Клиент системы, который писал боту: только ему бот может написать первым.
            $table->unsignedInteger('customer_id')->nullable()->index();
            $table->string('token', 40)->unique();
            $table->timestamps();
        });

        // Отписки — общие для всех списков: отписавшийся не получает ничего и ниоткуда.
        // kind: email (value — адрес) или telegram (value — номер клиента).
        Schema::create('broadcast_optouts', function (Blueprint $table) {
            $table->increments('id');
            $table->string('kind', 20);
            $table->string('value', 191);
            $table->timestamp('created_at')->nullable();
            $table->unique(['kind', 'value']);
        });

        Schema::create('broadcasts', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name', 191);
            $table->unsignedInteger('list_id');
            $table->boolean('send_email')->default(false);
            $table->unsignedInteger('mailbox_id')->nullable();
            $table->string('subject', 255)->nullable();
            $table->text('email_body')->nullable();
            $table->boolean('send_telegram')->default(false);
            // Бот: через него уходят сообщения в Telegram и на него ведёт ссылка-приглашение.
            $table->unsignedInteger('account_id')->nullable();
            $table->text('telegram_body')->nullable();
            $table->boolean('telegram_stop_hint')->default(true);
            // Писем в минуту: почта хостинга ограничивает отправку в час.
            $table->unsignedInteger('email_rate')->default(10);
            // draft — готовится, running — идёт, paused — остановлена, done — закончена.
            $table->string('status', 20)->default('draft')->index();
            $table->unsignedInteger('created_by')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        // Отправка одному получателю по одному каналу. Уникальность не даёт отправить
        // одному человеку дважды, даже если его вписали в список два раза.
        Schema::create('broadcast_deliveries', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('broadcast_id');
            $table->unsignedInteger('contact_id')->nullable();
            $table->string('channel', 20);
            $table->string('target', 191);
            $table->string('name', 191)->nullable();
            // pending — ждёт, sending — уходит прямо сейчас, sent, failed, skipped.
            $table->string('status', 20)->default('pending');
            $table->string('error', 500)->nullable();
            $table->unsignedInteger('conversation_id')->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['broadcast_id', 'status']);
            $table->unique(['broadcast_id', 'channel', 'target']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('broadcast_deliveries');
        Schema::dropIfExists('broadcasts');
        Schema::dropIfExists('broadcast_optouts');
        Schema::dropIfExists('broadcast_contacts');
        Schema::dropIfExists('broadcast_lists');
    }
}
