<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Кто писал какому боту.
 *
 * Бот мессенджера не может написать первым тому, кто ему ни разу не писал: так устроен
 * Telegram. Эта таблица — список тех, кому писать можно: человек, бот, его номер в
 * мессенджере и @имя (по нему находим человека, если в список рассылки вписали «@ivan»).
 * blocked_at — человек заблокировал бота: писать ему бесполезно.
 *
 * Заполняется приёмом сообщений; прежние переписки переносятся сюда же.
 */
class CreateChannelContacts extends Migration
{
    public function up()
    {
        Schema::create('channel_contacts', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('account_id');
            $table->unsignedInteger('customer_id');
            $table->string('external_id', 191);
            $table->string('username', 191)->nullable()->index();
            $table->string('name', 191)->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->timestamp('blocked_at')->nullable();
            $table->timestamps();

            $table->unique(['account_id', 'customer_id']);
        });

        // Прежние переписки: у кого с каким ботом уже был диалог.
        if (!Schema::hasTable('channel_accounts')) {
            return;
        }
        $rows = DB::table('conversations as c')
            ->join('channel_accounts as a', 'a.mailbox_id', '=', 'c.mailbox_id')
            ->join('customers as cu', 'cu.id', '=', 'c.customer_id')
            ->whereNotNull('cu.channel_id')
            ->groupBy('a.id', 'cu.id', 'cu.channel_id', 'cu.first_name', 'cu.last_name')
            ->selectRaw('a.id as account_id, cu.id as customer_id, cu.channel_id as external_id,'
                .' TRIM(CONCAT_WS(\' \', cu.first_name, cu.last_name)) as name, MAX(c.last_reply_at) as last_at')
            ->get();
        foreach ($rows as $r) {
            DB::table('channel_contacts')->insert([
                'account_id'      => $r->account_id,
                'customer_id'     => $r->customer_id,
                'external_id'     => $r->external_id,
                'name'            => $r->name,
                'last_message_at' => $r->last_at,
                'created_at'      => now(),
                'updated_at'      => now(),
            ]);
        }
    }

    public function down()
    {
        Schema::dropIfExists('channel_contacts');
    }
}
