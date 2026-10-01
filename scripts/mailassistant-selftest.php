<?php
/**
 * Самопроверка MailAssistant без сети и без ключа API.
 *
 * Вместо модели подставляется заглушка с заранее известными ответами. На реальных данных
 * прогоняются: разбор сообщений, сводка, область одного ящика, вопрос по делу, посторонний
 * вопрос, список «стоит открыть», журнал обращений. Всё выполняется в одной транзакции,
 * которая в конце откатывается, — в базе не остаётся ни разборов, ни записей журнала.
 *
 * Запуск на сервере:
 *   docker cp mailassistant-selftest.php fs-app:/tmp/
 *   docker exec -u nginx fs-app php /tmp/mailassistant-selftest.php
 */

require '/www/html/vendor/autoload.php';
$app = require '/www/html/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

class FakeLlm implements \Modules\MailAssistant\Services\Llm\LlmClient
{
    public $calls = [];
    public $last = '';
    private $script;

    public function __construct(callable $script)
    {
        $this->script = $script;
    }

    public function complete(string $system, string $user, array $options = []): \Modules\MailAssistant\Services\Llm\LlmResult
    {
        return $this->reply('text', $user);
    }

    public function completeJson(string $system, string $user, string $schemaName, array $schema, array $options = []): \Modules\MailAssistant\Services\Llm\LlmResult
    {
        $r = $this->reply($schemaName, $user);
        $r->json = json_decode($r->text, true);

        return $r;
    }

    private function reply(string $kind, string $user)
    {
        $this->calls[] = $kind;
        $this->last = $user;
        $r = new \Modules\MailAssistant\Services\Llm\LlmResult();
        $r->text = (string) ($this->script)($kind, $user);
        $r->model = 'fake';

        return $r;
    }
}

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

use Modules\MailAssistant\Services\Annotator;
use Modules\MailAssistant\Services\Assistant;
use Modules\MailAssistant\Services\ReadTracker;

$admin = App\User::where('role', App\User::ROLE_ADMIN)->orderBy('id')->first();
$before = DB::table('mailassistant_annotations')->count();

DB::beginTransaction();
try {
    echo "1. Разбор сообщений\n";
    $threads = App\Thread::whereIn('type', Assistant::INCOMING_TYPES)
        ->where('state', App\Thread::STATE_PUBLISHED)
        ->orderBy('id', 'desc')->limit(5)->get();
    check($threads->count() > 0, 'есть входящие для проверки: '.$threads->count());

    $fake = new FakeLlm(function ($kind) {
        return $kind === 'mail_annotation' ? json_encode([
            'summary'          => 'Проверочная суть',
            'facts'            => ['dates' => ['15.09'], 'amounts' => [], 'numbers' => ['1847'], 'request' => 'подтвердить срок'],
            'attention'        => true,
            'attention_reason' => 'просят подтвердить срок',
        ], JSON_UNESCAPED_UNICODE) : '';
    });
    $annotator = new Annotator($fake);
    foreach ($threads as $t) {
        $annotator->annotate($t);
    }
    $saved = DB::table('mailassistant_annotations')->whereIn('thread_id', $threads->pluck('id'))->where('status', 'ok')->count();
    check($saved === $threads->count(), "разобрано и сохранено: $saved из ".$threads->count());
    check(strpos($fake->last, 'Канал: почта') !== false, 'в задании модели подписан канал');
    check(strpos($fake->last, '--- текст сообщения ---') !== false, 'текст сообщения передан модели');

    $convIds = DB::table('mailassistant_annotations')->whereIn('thread_id', $threads->pluck('id'))
        ->pluck('conversation_id')->map(function ($v) { return (int) $v; })->unique()->values()->all();
    $first = $convIds[0];

    echo "2. Сводка за неделю, все ящики\n";
    $fake2 = new FakeLlm(function ($kind) use ($first) {
        return "На что обратить внимание:\n- проверка [#{$first}]\n- выдуманная ссылка [#999999]";
    });
    $s = (new Assistant($fake2, $admin))->summary('week');
    check($s['count'] > 0, 'сводка собрана по сообщениям: '.$s['count']);
    check(strpos($s['html'], '/conversation/'.$first) !== false, "ссылка на реальный диалог #$first стала рабочей ссылкой");
    check(strpos($s['html'], '[?]') !== false && strpos($s['html'], '999999') === false, 'ссылка на несуществующий диалог заменена на [?]');
    check(strpos($fake2->last, '| почта |') !== false, 'в строках сводки подписан канал');

    echo "3. Область одного ящика\n";
    $mbId = (int) DB::table('conversations')->where('id', $first)->value('mailbox_id');
    $a1 = new Assistant($fake2, $admin, $mbId);
    $items1 = $a1->items(now()->subDays(60));
    $ids1 = array_map(function ($i) { return (int) $i->conversation_id; }, $items1);
    $foreign = $ids1 ? DB::table('conversations')->whereIn('id', $ids1)->where('mailbox_id', '!=', $mbId)->count() : 0;
    check(count($items1) > 0 && $foreign === 0, 'выборка по ящику содержит только его диалоги: '.count($items1));
    check($a1->scopeLabel() === (string) App\Mailbox::find($mbId)->name, 'подпись области — название ящика');
    $a0 = new Assistant($fake2, $admin, 999999);
    check(count($a0->items(now()->subDays(60))) === 0, 'чужой или несуществующий ящик даёт пустую выборку');

    echo "4. Вопрос по делу\n";
    $subj = (string) DB::table('conversations')->where('id', $first)->value('subject');
    $word = 'test';
    foreach (preg_split('/[^\p{L}\p{N}]+/u', $subj, -1, PREG_SPLIT_NO_EMPTY) as $w) {
        if (mb_strlen($w) >= 4) {
            $word = mb_substr($w, 0, 6);
            break;
        }
    }
    $fake3 = new FakeLlm(function ($kind) use ($word, $first) {
        return $kind === 'mail_question'
            ? json_encode(['intent' => 'search', 'keywords' => [$word], 'want' => 'телефон', 'days' => 60], JSON_UNESCAPED_UNICODE)
            : "Нашёл в диалоге [#{$first}].";
    });
    $r = (new Assistant($fake3, $admin))->ask('Что писали про '.$word.'?');
    check($r['found'] > 0, "поиск по слову «{$word}» нашёл сообщений: ".$r['found']);
    check(strpos($fake3->last, '| почта |') !== false, 'в найденных сообщениях подписан канал');
    check(strpos($fake3->last, 'совпало слов поиска: ') !== false, 'у сообщений указано число совпавших слов');
    check(strpos($fake3->last, 'Нужно найти: телефон') !== false, 'модели передано, какие сведения нужны');
    check(strpos($r['html'], '/conversation/') !== false, 'в ответе рабочая ссылка на диалог');

    echo "4б. Извлечение контактов\n";
    $contacts = new ReflectionMethod(Assistant::class, 'contacts');
    $c = $contacts->invoke(new Assistant($fake3, $admin),
        "Хочу заказать два дивана. Звоните: 8 965 178-88-33 или +7 (905) 184-33-93, почта ivan.petrov@example.ru", null);
    check(strpos($c, '8 965 178-88-33') !== false && strpos($c, '+7 (905) 184-33-93') !== false, 'оба телефона извлечены: '.$c);
    check(strpos($c, 'ivan.petrov@example.ru') !== false, 'адрес почты извлечён');
    $clip = new ReflectionMethod(Assistant::class, 'clip');
    $long = str_repeat('текст письма ', 400).'Подпись: тел. 89651788833';
    check(strpos($clip->invoke(new Assistant($fake3, $admin), $long), '89651788833') !== false, 'в длинном письме конец с подписью сохранён');

    echo "5. Просьба сочинить текст и непонятный вопрос\n";
    $fake4 = new FakeLlm(function ($kind) {
        return $kind === 'mail_question'
            ? json_encode(['intent' => 'generate', 'keywords' => [], 'want' => '', 'days' => 30])
            : 'НЕ ДОЛЖНО ВЫЗЫВАТЬСЯ';
    });
    $r = (new Assistant($fake4, $admin))->ask('Напиши стихотворение про осень');
    check($fake4->calls === ['mail_question'], 'модель вызвана один раз — только чтобы разобрать вопрос');
    check(strpos($r['html'], 'не сочиняю') !== false, 'просьба сочинить текст отклонена программой');
    $fake5 = new FakeLlm(function ($kind) {
        return $kind === 'mail_question'
            ? json_encode(['intent' => 'search', 'keywords' => [], 'want' => 'телефон', 'days' => 60], JSON_UNESCAPED_UNICODE)
            : 'НЕ ДОЛЖНО ВЫЗЫВАТЬСЯ';
    });
    $r = (new Assistant($fake5, $admin))->ask('Дай телефон клиента');
    check($fake5->calls === ['mail_question'] && strpos($r['html'], 'Уточните') !== false, 'вопрос без предмета — просьба уточнить, без поиска');

    echo "5б. Широкий вопрос «что нового»\n";
    // Окно открыто на одном ящике, но обзор обязан смотреть все доступные.
    $oneMailbox = (int) DB::table('conversations')->where('id', $first)->value('mailbox_id');
    $fake6 = new FakeLlm(function ($kind) {
        return $kind === 'mail_question'
            ? json_encode(['intent' => 'overview', 'keywords' => [], 'want' => '', 'days' => 7])
            : 'Требует внимания: ничего срочного.';
    });
    $r = (new Assistant($fake6, $admin, $oneMailbox))->ask('Чё новенького?');
    check(count($fake6->calls) === 2, 'широкий вопрос: разбор и ответ, два обращения к модели');
    check(strpos($fake6->last, 'Область: все доступные сотруднику ящики') !== false,
        'обзор собирается по всем ящикам, а не по одному открытому');
    check(strpos($fake6->last, 'ЖДУТ ОТВЕТА:') !== false, 'в обзор попадает переписка без ответа');
    check(strpos($fake6->last, 'ЗАДАЧИ:') !== false, 'в обзор попадают незакрытые задачи');
    check($r['want'] === 'обзор', 'ответ помечен как обзор');

    echo "6. Стоит открыть\n";
    // В базе есть и настоящие разборы, поэтому проверяем свойства списка, а не его длину.
    $att = (new Assistant($fake4, $admin))->attention(60);
    $attIds = array_map(function ($i) { return (int) $i->conversation_id; }, $att);
    $unreadTest = array_values(array_diff($convIds, array_keys(ReadTracker::readSet($convIds))));
    check(!array_diff($unreadTest, $attIds), 'все неоткрытые проверочные диалоги в списке: '.count($unreadTest).' из '.count($unreadTest));
    $allFlagged = true;
    foreach ($att as $i) {
        $allFlagged = $allFlagged && (bool) $i->attention;
    }
    $readInList = array_intersect($attIds, array_keys(ReadTracker::readSet($attIds)));
    check($allFlagged && !$readInList, 'в списке только диалоги с сигналом и без открытия: '.count($att));
    check(count($attIds) === count(array_unique($attIds)), 'каждый диалог в списке один раз');
    $html = view('mailassistant::partials.attention_list', ['attention' => $att])->render();
    check(!$unreadTest || strpos($html, 'Почему: просят подтвердить срок') !== false, 'шаблон списка отрисовался');

    echo "7. Журнал обращений\n";
    $logged = DB::table('mailassistant_calls')->where('model', 'fake')->count();
    check($logged > 0, 'обращения записаны в журнал: '.$logged);
} catch (\Throwable $e) {
    $fail++;
    echo '  СБОЙ  — исключение '.get_class($e).': '.$e->getMessage().' в '.$e->getFile().':'.$e->getLine()."\n";
} finally {
    DB::rollBack();
}

$after = DB::table('mailassistant_annotations')->count();
$fakeLeft = DB::table('mailassistant_calls')->where('model', 'fake')->count();
echo "\nИтог: успешно $ok, сбоев $fail.\n";
echo 'Откат: разборов было '.$before.', стало '.$after.'; записей журнала от заглушки: '.$fakeLeft."\n";
exit($fail ? 1 : 0);
