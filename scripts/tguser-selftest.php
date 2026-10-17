<?php
/**
 * Самопроверка личного аккаунта Telegram и писем с оформлением — без входа в чей-либо
 * аккаунт и без отправки кому-либо.
 *
 * Запускается обёрткой scripts/tguser-selftest.sh: та заводит проверочное подключение
 * (setup), кладёт в очередь шлюза два сообщения — входящее с картинкой и отправленное
 * «с телефона» — и проверяет, что шлюз донёс их до переписки (check), после чего убирает
 * всё за собой (cleanup).
 *
 *   docker exec -u nginx inbox-app php /data/scripts/tguser-selftest.php setup|check|cleanup [id]
 */
require '/www/html/vendor/autoload.php';
$app = require '/www/html/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Conversation;
use App\Thread;
use Illuminate\Support\Facades\DB;
use Modules\Broadcasts\Services\Contacts;
use Modules\Broadcasts\Services\EmailContent;
use Modules\Broadcasts\Services\Placeholders;
use Modules\Broadcasts\Services\Sender;
use Modules\Channels\Entities\ChannelAccount;
use Modules\Channels\Services\Accounts;
use Modules\Channels\Services\ChannelRegistry;
use Modules\Telegram\Services\TelegramUserDriver;

const PEER = 2000000001;   // такого человека нет: проверяем путь сообщения, не трогая живых людей

$mode = $argv[1] ?? '';
$fails = 0;
$check = function ($ok, $text) use (&$fails) {
    echo($ok ? "  ok    — " : "  СБОЙ  — "), $text, PHP_EOL;
    if (!$ok) {
        $fails++;
    }
};

if ($mode === 'setup') {
    $account = new ChannelAccount();
    $account->driver = TelegramUserDriver::KEY;
    $account->name = 'selftest-tguser';
    $account->active = true;
    $account->setSetting('identity', 'selftest');
    $account->setSetting('owner_user_id', (int) \App\User::where('role', \App\User::ROLE_ADMIN)->orderBy('id')->value('id'));
    $account->save();
    $mailbox = new \App\Mailbox();
    $mailbox->fill(['name' => 'selftest-tguser', 'email' => 'tguser-selftest-'.$account->id.'@selftest.local', 'in_protocol' => 0]);
    $mailbox->save();
    $account->mailbox_id = $mailbox->id;
    $account->save();
    echo json_encode(['id' => $account->id, 'url' => $account->webhookUrl(), 'secret' => $account->webhookSecret()]), PHP_EOL;
    exit(0);
}

$id = (int) ($argv[2] ?? 0);
$account = ChannelAccount::find($id);
if (!$account || $account->name !== 'selftest-tguser') {
    echo "нет проверочного подключения {$id}\n";
    exit(1);
}

if ($mode === 'check') {
    echo "1. Шлюз донёс сообщения до переписки\n";
    $conv = Conversation::where('mailbox_id', $account->mailbox_id)->orderBy('id')->first();
    $check((bool) $conv, 'входящее сообщение открыло чат в ящике аккаунта');
    if ($conv) {
        $threads = Thread::where('conversation_id', $conv->id)->orderBy('id')->get();
        $in = $threads->firstWhere('type', Thread::TYPE_CUSTOMER);
        $out = $threads->firstWhere('type', Thread::TYPE_MESSAGE);
        $check($in && strpos($in->body, 'Привет из шлюза') !== false, 'текст клиента на месте');
        $check($in && \App\Attachment::where('thread_id', $in->id)->exists(), 'картинка клиента сохранена вложением');
        $check((int) $conv->channel === TelegramUserDriver::CODE && optional($conv->customer)->channel_id == PEER,
            'чат помечен личным аккаунтом, клиент — по его номеру Telegram');
        $check($out && strpos($out->body, 'Ответ с телефона') !== false, 'ответ, написанный на телефоне, лёг ответом сотрудника');
        $check($out && DB::table('channel_messages')->where('external_id', 'out:'.$out->id)->exists(),
            'у ответа с телефона отметка «уже отправлено» — система не отправит его второй раз');
        $check((bool) DB::table('channel_contacts')->where('account_id', $account->id)->where('username', 'selftest_peer')->exists(),
            'собеседник запомнен вместе с @именем');
    }

    echo "2. Рассылка через личный аккаунт\n";
    $listId = DB::table('broadcast_lists')->insertGetId(['name' => 'selftest '.uniqid(), 'created_at' => now(), 'updated_at' => now()]);
    [$rows] = Contacts::parse("Иван; @ivan_selftest\nПётр; 8 (999) 000-00-01\nБез телеграма; nobody@example.com");
    $check(($rows[1]['phone'] ?? '') === '79990000001', 'номер «8 (999) …» узнан и приведён к 7999…');
    Contacts::add($listId, $rows);
    $plan = Sender::plan((object) ['list_id' => $listId, 'send_email' => false, 'send_telegram' => true, 'account_id' => $account->id]);
    $targets = array_column($plan['telegram'], 'target', 'name');
    $check(($targets['Иван'] ?? '') === 'tg:@ivan_selftest' && ($targets['Пётр'] ?? '') === 'tg:+79990000001',
        'кто не писал — найдётся при отправке по @имени или номеру');
    $skipped = array_values(array_filter($plan['telegram'], function ($r) {
        return $r['status'] === 'skipped';
    }));
    $check(count($skipped) === 1 && strpos($skipped[0]['error'], 'ни @имени, ни телефона') !== false, 'без @имени и телефона — пропущен с причиной');
    DB::table('broadcast_contacts')->where('list_id', $listId)->delete();
    DB::table('broadcast_lists')->where('id', $listId)->delete();

    echo "3. Письмо с оформлением\n";
    $html = Placeholders::applyHtml('<p>Здравствуйте, {имя}!</p><p><a href="http://%7B%D1%81%D1%81%D1%8B%D0%BB%D0%BA%D0%B0_%D0%BD%D0%B0_%D0%B1%D0%BE%D1%82%D0%B0%7D">Бот</a> {ссылка_на_бота}</p>',
        ['name' => 'Анна <b>', 'botLink' => 'https://t.me/x_bot?start=c1']);
    $check(strpos($html, 'Анна &lt;b&gt;') !== false, 'имя подставлено и экранировано');
    $check(substr_count($html, 'href="https://t.me/x_bot?start=c1"') === 2, 'ссылка на бота — и в адресе кнопки (закодированном редактором), и текстом');
    $doc = EmailContent::document('html', '<p>Тело</p>', 'https://example.com/u', 'Школа');
    $check(strpos($doc, '<p>Тело</p>') !== false && strpos($doc, 'Отписаться') !== false, 'письмо из редактора — в шаблоне, с отпиской');
    $raw = EmailContent::document('raw', '<html><body><h1>Своё</h1></body></html>', 'https://example.com/u', 'Школа');
    $check(strpos($raw, '<h1>Своё</h1>') !== false && stripos($raw, 'Отписаться') < stripos($raw, '</body>'), 'готовый HTML — как есть, отписка внутри body');
    $clean = EmailContent::clean('<p onclick="x()">a</p><script>alert(1)</script>');
    $check(strpos($clean, 'script') === false && strpos($clean, 'onclick') === false, 'скрипты и обработчики вычищены');
    $png = base64_encode(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
    $inlined = EmailContent::inlineDataImages('<img src="data:image/png;base64,'.$png.'">');
    preg_match('~src="([^"]+)"~', $inlined, $m);
    $path = isset($m[1]) ? storage_path('app/public/broadcasts/'.basename($m[1])) : '';
    $check($path !== '' && is_file($path) && strpos($m[1], '/storage/broadcasts/') !== false,
        'картинка из буфера обмена (data:) стала файлом со ссылкой');
    if ($path !== '' && is_file($path)) {
        @unlink($path);
    }
    $plain = EmailContent::plain('html', '<p>Первый</p><p><a href="https://example.com">ссылка</a></p>', '');
    $check(strpos($plain, 'Первый') !== false && strpos($plain, '<') === false, 'текстовая часть письма — без разметки');

    echo $fails ? "\nИтог: сбоев {$fails}\n" : "\nИтог: всё сошлось\n";
    exit($fails ? 1 : 0);
}

if ($mode === 'cleanup') {
    $users = \App\User::count();
    $convIds = Conversation::where('mailbox_id', $account->mailbox_id)->pluck('id')->all();
    $customerIds = Conversation::whereIn('id', $convIds ?: [0])->pluck('customer_id')->filter()->unique()->all();
    foreach (\App\Attachment::whereIn('thread_id', Thread::whereIn('conversation_id', $convIds ?: [0])->pluck('id'))->get() as $a) {
        try {
            $a->delete();
        } catch (\Throwable $e) {
        }
    }
    Thread::whereIn('conversation_id', $convIds ?: [0])->delete();
    DB::table('channel_messages')->whereIn('conversation_id', $convIds ?: [0])->delete();
    DB::table('channel_messages')->where('external_id', 'like', $account->id.':%')->delete();
    DB::table('conversation_folder')->whereIn('conversation_id', $convIds ?: [0])->delete();
    Conversation::whereIn('id', $convIds ?: [0])->delete();
    DB::table('channel_contacts')->where('account_id', $account->id)->delete();
    foreach ($customerIds as $cid) {
        if (!Conversation::where('customer_id', $cid)->exists()) {
            DB::table('customer_channel')->where('customer_id', $cid)->delete();
            \App\Customer::where('id', $cid)->delete();
        }
    }
    $mailbox = \App\Mailbox::find($account->mailbox_id);
    if ($mailbox) {
        DB::table('folders')->where('mailbox_id', $mailbox->id)->delete();
        Accounts::deleteMailbox($mailbox);
    }
    $account->delete();
    ChannelRegistry::forget();
    $check(\App\User::count() === $users, 'сотрудники на месте: '.\App\User::count());
    $check(!ChannelAccount::where('name', 'selftest-tguser')->exists(), 'проверочное подключение удалено');
    exit($fails ? 1 : 0);
}

echo "режим: setup | check <id> | cleanup <id>\n";
exit(1);
