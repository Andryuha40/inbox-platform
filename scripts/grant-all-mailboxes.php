<?php
/**
 * Открыть всем сотрудникам доступ ко всем ящикам.
 *
 * По умолчанию новый ящик не виден никому, кроме администраторов: сотруднику нужно
 * отдельно поставить галочку в настройках ящика. Для небольшой команды, где все
 * работают со всей почтой, это лишняя возня — и источник тихих недоразумений
 * («мне не приходят письма», а ему просто не открыли ящик).
 *
 * Запуск после добавления ящика:
 *   docker exec -u nginx inbox-app php /data/scripts/grant-all-mailboxes.php
 *
 * Команду безопасно запускать повторно: она только добавляет доступ, ничего не отнимает.
 * Если кому-то ящик видеть не нужно, снимите галочку в настройках ящика — и не запускайте
 * эту команду после этого, иначе доступ вернётся.
 */
require '/www/html/vendor/autoload.php';
$app = require '/www/html/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Mailbox;
use App\User;

$userIds = User::pluck('id')->all();
if (!$userIds) {
    echo "в системе нет ни одного сотрудника\n";
    exit(1);
}

$changed = 0;
foreach (Mailbox::all() as $mailbox) {
    $before = $mailbox->users()->pluck('users.id')->all();
    $missing = array_diff($userIds, $before);
    if ($missing) {
        $mailbox->users()->syncWithoutDetaching($userIds);
        $changed++;
    }
    printf("  %-30s доступ у %d из %d сотрудников%s\n",
        $mailbox->email, count($userIds), count($userIds),
        $missing ? ' (добавлено: '.count($missing).')' : '');
}

// Счётчики папок пересчитываются, иначе у новых людей списки будут пустыми до первого письма.
foreach (Mailbox::all() as $mailbox) {
    $mailbox->updateFoldersCounters();
}

echo $changed
    ? "  изменено ящиков: $changed\n"
    : "  всё и так открыто всем, менять нечего\n";
