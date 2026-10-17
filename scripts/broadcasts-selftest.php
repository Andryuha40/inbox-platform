<?php
/**
 * Самопроверка рассылок — без отправки кому-либо.
 *
 * Проверяет то, на чём рассылка ломается молча: разбор вставленного списка, подстановки,
 * кто и почему не получит (не писал боту, отписался, нет адреса), отписка /stop и
 * возврат /start, привязка по личной ссылке-приглашению.
 *
 * Запуск в контейнере:
 *   docker exec -u nginx inbox-app php /data/scripts/broadcasts-selftest.php
 *
 * После себя убирает: проверочный список, получателей, отписки и рассылку.
 */
require '/www/html/vendor/autoload.php';
$app = require '/www/html/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Modules\Broadcasts\Services\Contacts;
use Modules\Broadcasts\Services\Placeholders;
use Modules\Broadcasts\Services\Sender;

$fails = 0;
$check = function ($ok, $text) use (&$fails) {
    echo($ok ? "  ok    — " : "  СБОЙ  — "), $text, PHP_EOL;
    if (!$ok) {
        $fails++;
    }
};

$listId = null;
$broadcastId = null;
$fakeCustomer = 2000000000;   // такого клиента нет: проверяем логику, не трогая живых людей
$usersBefore = \App\User::count();

try {
    echo "1. Разбор вставленного списка\n";
    [$rows, $bad] = Contacts::parse("Имя; Почта; Telegram\nИван Петров; IVAN@mail.ru; @ivan_test\nmaria@yandex.ru, Мария\nhttps://t.me/olga_kk\nпросто текст");
    $check(count($rows) === 3 && $bad === 2, 'узнано 3 человека, пропущено 2 строки (заголовок и текст без адреса)');
    $check(($rows[0]['email'] ?? '') === 'ivan@mail.ru' && ($rows[0]['tg_username'] ?? '') === 'ivan_test'
        && ($rows[0]['name'] ?? '') === 'Иван Петров', 'имя, почта и @имя в одной строке разобраны, почта в нижнем регистре');
    $check(($rows[2]['tg_username'] ?? '') === 'olga_kk', 'ссылка t.me/имя узнана как Telegram');

    echo "2. Подстановки\n";
    $check(Placeholders::apply('Здравствуйте, {имя}!', ['name' => 'Анна'], false) === 'Здравствуйте, Анна!', 'имя подставляется');
    $check(Placeholders::apply('Здравствуйте, {имя}!', ['name' => ''], false) === 'Здравствуйте!', 'без имени — без «, !»');
    $html = Placeholders::textToHtml("Первый абзац\nстрока\n\nСсылка https://example.com/a?b=1.");
    $check(substr_count($html, '<p') === 2 && strpos($html, 'href="https://example.com/a?b=1"') !== false,
        'абзацы и ссылки в письме, точка после ссылки не вошла в адрес');
    $check(strpos(Placeholders::textToHtml('<script>x</script>'), '<script>') === false, 'разметка из текста экранируется');

    echo "3. Список и повторы\n";
    $listId = DB::table('broadcast_lists')->insertGetId(['name' => 'selftest '.uniqid(), 'created_at' => now(), 'updated_at' => now()]);
    $added = Contacts::add($listId, $rows);
    $again = Contacts::add($listId, $rows);
    $check($added === 3 && $again === 0, 'добавлено 3, повторное добавление ничего не задвоило');

    echo "4. Кому уйдёт\n";
    $ivan = DB::table('broadcast_contacts')->where('list_id', $listId)->where('email', 'ivan@mail.ru')->first();
    DB::table('broadcast_contacts')->where('id', $ivan->id)->update(['customer_id' => $fakeCustomer]);
    $account = \Modules\Channels\Services\ChannelRegistry::accounts()[0] ?? null;
    $b = (object) ['id' => 0, 'list_id' => $listId, 'send_email' => true, 'send_telegram' => (bool) $account,
                   'account_id' => $account ? $account->id : null];
    Contacts::optOut('email', 'maria@yandex.ru');
    $summary = Sender::summary(Sender::plan($b));
    $check(($summary['email']['ok'] ?? 0) === 1, 'письмо получит 1 (Иван)');
    $check(($summary['email']['skipped']['отписался от рассылок'] ?? 0) === 1 && ($summary['email']['skipped']['нет адреса почты'] ?? 0) === 1,
        'Мария пропущена — отписалась, Ольга — нет адреса');
    if ($account) {
        $check(($summary['telegram']['ok'] ?? 0) === 0
            && array_sum($summary['telegram']['skipped'] ?? []) === 3,
            'в Telegram никто: эти люди боту не писали — бот не может написать первым');

        echo "5. /stop и /start\n";
        DB::table('channel_contacts')->insert(['account_id' => $account->id, 'customer_id' => $fakeCustomer,
            'external_id' => 'selftest', 'created_at' => now(), 'updated_at' => now()]);
        $check((Sender::summary(Sender::plan($b))['telegram']['ok'] ?? 0) === 1, 'написал боту — бот может писать ему первым');
        Contacts::optOut('telegram', (string) $fakeCustomer);
        $check((Sender::summary(Sender::plan($b))['telegram']['skipped']['отписался (/stop)'] ?? 0) === 1, 'после /stop — пропущен');
        Contacts::onMessage((object) ['customer_id' => $fakeCustomer], ['text' => '/start'], null);
        $check(!Contacts::isOptedOut('telegram', (string) $fakeCustomer), '/start возвращает подписку');

        echo "6. Личная ссылка-приглашение\n";
        $olga = DB::table('broadcast_contacts')->where('list_id', $listId)->where('tg_username', 'olga_kk')->first();
        Contacts::onMessage((object) ['customer_id' => $fakeCustomer + 1], ['text' => '/start c'.$olga->token], null);
        $check((int) DB::table('broadcast_contacts')->where('id', $olga->id)->value('customer_id') === $fakeCustomer + 1,
            'нажала «Запустить» по ссылке — привязана к своему Telegram');
        $check(strpos(Contacts::inviteLink($olga, $account), 'start=c'.$olga->token) !== false || !$account->setting('username'),
            'ссылка ведёт на бота с личным кодом');
    }

    echo "7. Запуск не задваивает отправку\n";
    $broadcastId = DB::table('broadcasts')->insertGetId(['name' => 'selftest', 'list_id' => $listId, 'send_email' => 1,
        'mailbox_id' => (int) \App\Mailbox::orderBy('id')->value('id'), 'subject' => 's', 'email_body' => 'b',
        'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);
    $row = DB::table('broadcasts')->where('id', $broadcastId)->first();
    Sender::start($row);
    $n1 = DB::table('broadcast_deliveries')->where('broadcast_id', $broadcastId)->count();
    DB::table('broadcasts')->where('id', $broadcastId)->update(['status' => 'paused']);
    Sender::start(DB::table('broadcasts')->where('id', $broadcastId)->first());
    $n2 = DB::table('broadcast_deliveries')->where('broadcast_id', $broadcastId)->count();
    $check($n1 === 3 && $n2 === 3, 'строк отправки 3, после «Продолжить» по-прежнему 3');
    // Не даём планировщику разослать проверочное письмо.
    DB::table('broadcasts')->where('id', $broadcastId)->update(['status' => 'paused']);
} catch (\Throwable $e) {
    echo "  СБОЙ  — исключение: ", mb_substr($e->getMessage(), 0, 300), PHP_EOL;
    $fails++;
}

echo "8. Уборка\n";
try {
    if ($broadcastId) {
        DB::table('broadcast_deliveries')->where('broadcast_id', $broadcastId)->delete();
        DB::table('broadcasts')->where('id', $broadcastId)->delete();
    }
    if ($listId) {
        DB::table('broadcast_contacts')->where('list_id', $listId)->delete();
        DB::table('broadcast_lists')->where('id', $listId)->delete();
    }
    DB::table('broadcast_optouts')->where('kind', 'email')->where('value', 'maria@yandex.ru')->delete();
    DB::table('broadcast_optouts')->where('kind', 'telegram')->whereIn('value', [(string) $fakeCustomer, (string) ($fakeCustomer + 1)])->delete();
    DB::table('channel_contacts')->where('external_id', 'selftest')->delete();
    $check(\App\User::count() === $usersBefore, 'сотрудники на месте');
    $check(!DB::table('broadcast_lists')->where('name', 'like', 'selftest %')->exists(), 'проверочные данные удалены');
} catch (\Throwable $e) {
    echo "  СБОЙ  — уборка: ", mb_substr($e->getMessage(), 0, 300), PHP_EOL;
    $fails++;
}

echo $fails ? "\nИтог: сбоев {$fails}\n" : "\nИтог: всё сошлось\n";
exit($fails ? 1 : 0);
