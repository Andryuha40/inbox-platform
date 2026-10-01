<?php
/**
 * Самопроверка модуля «Доска задач». Всё в одной транзакции с откатом — в базе
 * не остаётся ни задач, ни изменений порядка.
 *
 * Запуск на сервере:
 *   docker cp taskboard-selftest.php fs-app:/tmp/
 *   docker exec -u nginx fs-app php /tmp/taskboard-selftest.php
 */

require '/www/html/vendor/autoload.php';
$app = require '/www/html/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Modules\TaskBoard\Services\TaskBoard;

$ok = 0;
$fail = 0;
function check($cond, $msg)
{
    global $ok, $fail;
    if ($cond) {
        $ok++;
        echo "  ok    — $msg\n";
    } else {
        $fail++;
        echo "  СБОЙ  — $msg\n";
    }
}

$admin = App\User::where('role', App\User::ROLE_ADMIN)->orderBy('id')->first();
$staff = App\User::where('role', '!=', App\User::ROLE_ADMIN)->where('status', App\User::STATUS_ACTIVE)->orderBy('id')->first();
$before = DB::table('kanban_tasks')->count();

function newTask(array $fields)
{
    return DB::table('kanban_tasks')->insertGetId($fields + [
        'position'   => TaskBoard::nextPosition($fields['column_id']),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

DB::beginTransaction();
try {
    echo "1. Колонки\n";
    $cols = TaskBoard::columns();
    check(count($cols) >= 2, 'колонки: '.implode(', ', array_map(function ($c) { return $c->name; }, $cols)));
    $first = $cols[0];
    $doneCol = null;
    foreach ($cols as $c) {
        if ((bool) $c->is_done) {
            $doneCol = $c;
        }
    }
    check($doneCol !== null, 'есть колонка «выполнено»: '.($doneCol ? $doneCol->name : '—'));

    echo "2. Задача, заведённая руками\n";
    $manualId = newTask(['title' => 'Проверочная задача', 'column_id' => $first->id, 'source' => 'manual', 'created_by' => $admin->id]);
    check(TaskBoard::find($admin, $manualId) !== null, 'видна администратору');
    if ($staff) {
        check(TaskBoard::find($staff, $manualId) !== null, 'видна обычному сотруднику (задачи без переписки видят все)');
    }
    check(TaskBoard::sourceLabel(TaskBoard::find($admin, $manualId)) === 'вручную', 'источник — «вручную»');

    echo "3. Задача из переписки и права\n";
    $conv = DB::table('conversations')->orderBy('id', 'desc')->first();
    $draft = TaskBoard::draftFromConversation((int) $conv->id);
    check(($draft['title'] ?? '') !== '', 'заготовка из диалога: «'.mb_substr($draft['title'] ?? '', 0, 50).'»');
    check(($draft['description'] ?? '') !== '', 'описание заготовки заполнено: «'.mb_substr($draft['description'] ?? '', 0, 60).'»');
    $convTaskId = newTask(['title' => $draft['title'], 'column_id' => $first->id, 'conversation_id' => $conv->id,
                           'source' => 'conversation', 'created_by' => $admin->id]);
    check(TaskBoard::find($admin, $convTaskId) !== null, 'видна администратору');
    if ($staff) {
        $expected = $staff->hasAccessToMailbox($conv->mailbox_id);
        check((TaskBoard::find($staff, $convTaskId) !== null) === $expected,
            'сотруднику видна, только если есть доступ к ящику диалога ('.($expected ? 'доступ есть' : 'доступа нет').')');
    }
    check(TaskBoard::sourceLabel(TaskBoard::find($admin, $convTaskId)) === 'почта', 'источник подписан каналом: '.TaskBoard::sourceLabel(TaskBoard::find($admin, $convTaskId)));
    check(TaskBoard::canUseConversation($admin, $conv->id), 'администратор может привязать задачу к диалогу');

    echo "4. Перенос\n";
    TaskBoard::move($manualId, (int) $doneCol->id, 0);
    $t = DB::table('kanban_tasks')->where('id', $manualId)->first();
    check((int) $t->column_id === (int) $doneCol->id && $t->done_at !== null, 'перенос в «'.$doneCol->name.'» отмечает выполненной');
    TaskBoard::move($manualId, (int) $first->id, 0);
    $t = DB::table('kanban_tasks')->where('id', $manualId)->first();
    check($t->done_at === null, 'возврат из «'.$doneCol->name.'» снимает отметку');
    $positions = array_map('intval', DB::table('kanban_tasks')->where('column_id', $first->id)->orderBy('position')->pluck('position')->all());
    check($positions === range(1, count($positions)), 'порядок в колонке без дыр: '.implode(',', $positions));
    $topId = (int) DB::table('kanban_tasks')->where('column_id', $first->id)->orderBy('position')->value('id');
    check($topId === $manualId, 'задача, перенесённая на позицию 0, стоит первой');

    echo "5. Карточка отрисовывается\n";
    $html = view('taskboard::partials.card', ['t' => TaskBoard::find($admin, $convTaskId), 'done' => false])->render();
    check(strpos($html, 'диалог #'.$conv->number) !== false && strpos($html, 'draggable="true"') !== false, 'карточка со ссылкой на диалог и перетаскиванием');
} catch (\Throwable $e) {
    $fail++;
    echo '  СБОЙ  — исключение '.get_class($e).': '.$e->getMessage().' в '.$e->getFile().':'.$e->getLine()."\n";
} finally {
    DB::rollBack();
}

echo "\nИтог: успешно $ok, сбоев $fail.\n";
echo 'Откат: задач было '.$before.', стало '.DB::table('kanban_tasks')->count()."\n";
exit($fail ? 1 : 0);
