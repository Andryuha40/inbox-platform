<?php
/**
 * Проверка истории переписки: запись — чтение — показ на странице — удаление следа.
 * Запуск в контейнере: docker exec -u nginx fs-app php /data/scripts/mailassistant-history-check.php
 */
require '/www/html/vendor/autoload.php';
$app = require '/www/html/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Modules\MailAssistant\Services\ChatHistory;

$userId = 1;
$mark = 'Проверка истории '.uniqid();
$fails = 0;
$say = function ($ok, $text) use (&$fails) {
    echo($ok ? "  ok    — " : "  СБОЙ  — "), $text, PHP_EOL;
    if (!$ok) {
        $fails++;
    }
};

$time = ChatHistory::add($userId, null, $mark, [
    'title' => 'Ответ — все ящики',
    'note'  => 'искал: проверка',
    'html'  => '<p>строка ответа</p>',
]);
$say((bool) preg_match('/^\d\d:\d\d$/', (string) $time), 'запись вернула время показа: '.$time);

$rows = ChatHistory::recent($userId, 30);
$last = end($rows);
$say($last && $last->prompt === $mark, 'последняя запись в истории — только что добавленная');
$say($last && $last->html === '<p>строка ответа</p>', 'ответ сохранён целиком');

// Порядок разговора: старые сверху, свежие снизу.
$ids = array_map(function ($r) { return $r->id; }, $rows);
$sorted = $ids;
sort($sorted);
$say($ids === $sorted, 'разговор идёт сверху вниз, свежее — внизу');

// Чужую историю не видно.
$other = ChatHistory::recent(999999, 30);
$say($other === [], 'история другого сотрудника пуста');

DB::table(ChatHistory::TABLE)->where('prompt', $mark)->delete();
$say(DB::table(ChatHistory::TABLE)->where('prompt', $mark)->count() === 0, 'след проверки убран');

echo $fails ? "ИТОГ: сбоев $fails\n" : "ИТОГ: всё сошлось\n";
exit($fails ? 1 : 0);
