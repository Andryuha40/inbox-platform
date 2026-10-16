<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Подключения каналов: несколько ботов одного мессенджера.
 *
 * Раньше у драйвера было одно подключение — токен и ящик в общих настройках. Теперь
 * подключений сколько угодно, у каждого свой служебный ящик: по ящику диалог знает,
 * через какого бота отвечать, а права «кто видит этого бота» — это права на ящик,
 * как во всём остальном ядре.
 *
 * Прежнее единственное подключение переносится сюда же, его адрес вебхука продолжает
 * работать — переписка и сам бот ничего не замечают.
 */
class CreateChannelAccounts extends Migration
{
    public function up()
    {
        Schema::create('channel_accounts', function (Blueprint $table) {
            $table->increments('id');
            $table->string('driver', 50)->index();
            // Как показывать в интерфейсе: «@shop_bot».
            $table->string('name', 191);
            // Один ящик — одно подключение: по ящику определяется, через кого отвечать.
            $table->unsignedInteger('mailbox_id')->nullable()->unique();
            // Обычные значения (имя бота, его номер) — открыто, секреты — зашифрованно.
            $table->text('settings')->nullable();
            $table->text('secrets')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        $this->moveLegacySettings();
    }

    public function down()
    {
        Schema::dropIfExists('channel_accounts');
    }

    /** Прежние настройки «драйвер — один ящик» становятся первым подключением драйвера. */
    private function moveLegacySettings(): void
    {
        $rows = DB::table('options')->where('name', 'like', 'channels.%.mailbox_id')->get();
        foreach ($rows as $row) {
            $parts = explode('.', $row->name);
            $driver = $parts[1] ?? '';
            $mailboxId = (int) \App\Option::get($row->name, 0);
            if ($driver === '' || !$mailboxId || DB::table('channel_accounts')->where('mailbox_id', $mailboxId)->exists()) {
                continue;
            }

            $secrets = [];
            foreach (['token' => 'token', 'webhook_secret' => 'webhook_secret'] as $old => $new) {
                $encrypted = (string) \App\Option::get('channels.'.$driver.'.'.$old, '');
                if ($encrypted === '') {
                    continue;
                }
                try {
                    $secrets[$new] = (string) \Helper::decrypt($encrypted);
                } catch (\Throwable $e) {
                    \Log::error('[channels] перенос '.$old.' канала '.$driver.': '.$e->getMessage());
                }
            }

            $mailboxName = (string) DB::table('mailboxes')->where('id', $mailboxId)->value('name');
            DB::table('channel_accounts')->insert([
                'driver'     => $driver,
                'name'       => $mailboxName !== '' ? $mailboxName : ucfirst($driver),
                'mailbox_id' => $mailboxId,
                'settings'   => json_encode([], JSON_UNESCAPED_UNICODE),
                'secrets'    => $secrets ? \Helper::encrypt(json_encode($secrets)) : null,
                'active'     => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
