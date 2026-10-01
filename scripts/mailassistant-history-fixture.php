<?php
/**
 * Временная запись в истории переписки — чтобы проверить, что она выводится на странице.
 * Запуск: php /data/scripts/mailassistant-history-fixture.php add|del
 */
require '/www/html/vendor/autoload.php';
$app = require '/www/html/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Modules\MailAssistant\Services\ChatHistory;

$mark = 'ПРОВЕРКА-ПОКАЗА-ИСТОРИИ';

if (($argv[1] ?? '') === 'add') {
    ChatHistory::add(1, null, $mark, [
        'title' => 'Ответ — все ящики',
        'note'  => 'искал: проверка',
        'html'  => '<p>строка ответа из истории</p>',
    ]);
    echo "добавлено\n";
    exit(0);
}

DB::table(ChatHistory::TABLE)->where('prompt', $mark)->delete();
echo "убрано: осталось ", DB::table(ChatHistory::TABLE)->where('prompt', $mark)->count(), "\n";
