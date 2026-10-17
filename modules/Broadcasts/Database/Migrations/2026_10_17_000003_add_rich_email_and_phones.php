<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Письмо с оформлением (картинки, ссылки, свой HTML) и вложениями; телефоны в списках —
 * личный аккаунт Telegram находит человека по номеру; причина, по которой рассылка
 * остановилась сама (Telegram ограничил отправку).
 */
class AddRichEmailAndPhones extends Migration
{
    public function up()
    {
        Schema::table('broadcasts', function (Blueprint $table) {
            // text — прежние письма простым текстом, html — из редактора, raw — готовый HTML целиком.
            $table->string('email_format', 10)->default('text')->after('email_body');
            $table->text('email_files')->nullable()->after('email_format');
            $table->string('pause_reason', 500)->nullable()->after('status');
        });
        // Письмо с картинками и вёрсткой не помещается в 64 КБ обычного текстового поля.
        DB::statement('ALTER TABLE `'.DB::getTablePrefix().'broadcasts` MODIFY `email_body` MEDIUMTEXT NULL');

        Schema::table('broadcast_contacts', function (Blueprint $table) {
            $table->string('phone', 32)->nullable()->after('tg_username');
        });
    }

    public function down()
    {
        Schema::table('broadcast_contacts', function (Blueprint $table) {
            $table->dropColumn('phone');
        });
        Schema::table('broadcasts', function (Blueprint $table) {
            $table->dropColumn(['email_format', 'email_files', 'pause_reason']);
        });
    }
}
