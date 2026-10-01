<?php
// Вывод хуков TaskBoard на странице диалога — без отрисовки всей страницы (из командной строки
// её шаблон падает на old('body') без сессии). Проверяем ровно то, что добавляет модуль.
// Запуск: php render-hooks.php <conversation_id> <user_id>
require '/www/html/vendor/autoload.php';
$app = require '/www/html/bootstrap/app.php';
$app->instance('request', Illuminate\Http\Request::create('/conversation/'.$argv[1], 'GET'));
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
auth()->setUser(App\User::find((int) $argv[2]));

$conversation = App\Conversation::find((int) $argv[1]);
$mailbox = $conversation->mailbox;
$checks = [
    'conversation.action_buttons'   => [[$conversation, $mailbox], ['glyphicon-tasks', 'conversation_id='.$conversation->id]],
    'conversation.after_prev_convs' => [[$conversation->customer, $conversation, $mailbox], ['kb-conv-tasks', 'По этому диалогу задач нет']],
];
$ok = true;
foreach ($checks as $hook => [$args, $markers]) {
    ob_start();
    \Eventy::action($hook, ...$args);
    $html = ob_get_clean();
    echo "$hook — ".strlen($html)." байт\n";
    foreach ($markers as $m) {
        $found = strpos($html, $m) !== false;
        $ok = $ok && $found;
        echo '  '.($found ? 'есть ' : 'НЕТ  ').$m."\n";
    }
}
exit($ok ? 0 : 1);
