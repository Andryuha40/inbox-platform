<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Картинка к сообщению рассылки в Telegram: файл лежит в storage/app/broadcasts. */
class AddTelegramImageToBroadcasts extends Migration
{
    public function up()
    {
        Schema::table('broadcasts', function (Blueprint $table) {
            $table->string('telegram_image', 191)->nullable()->after('telegram_body');
            $table->string('telegram_image_name', 191)->nullable()->after('telegram_image');
            $table->string('telegram_image_mime', 100)->nullable()->after('telegram_image_name');
        });
    }

    public function down()
    {
        Schema::table('broadcasts', function (Blueprint $table) {
            $table->dropColumn(['telegram_image', 'telegram_image_name', 'telegram_image_mime']);
        });
    }
}
