<?php
/**
 * Самопроверка основы каналов: приём сообщения, защита от повторов, вложения,
 * продолжение диалога, отправка ответа (один раз и без прошлой переписки),
 * поведение при неудачной отправке и данные раздела «Мессенджеры».
 *
 * Проверяет ровно то, что ломается в бою и чего не видно на глаз:
 *   - повторный вебхук не должен удваивать сообщение в переписке;
 *   - файл должен попасть в диалог и зажечь скрепку;
 *   - ответ, который не ушёл в мессенджер, должен оставить заметку, а не пропасть молча.
 *
 * Запуск в контейнере:
 *   docker exec -u nginx inbox-app php /data/scripts/channels-selftest.php
 *
 * После себя всё убирает: проверочный диалог, клиента, вложение и отметки сообщений.
 */
require '/www/html/vendor/autoload.php';
$app = require '/www/html/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Attachment;
use App\Conversation;
use App\Thread;
use Illuminate\Support\Facades\DB;
use Modules\Channels\Contracts\ChannelDriver;
use Modules\Channels\Services\Intake;
use Modules\Channels\Services\Messenger;
use Modules\Channels\Services\Outgoing;

/** Проверочный драйвер: отправка всегда не удаётся — это и проверяем. */
class SelftestFailingDriver implements ChannelDriver
{
    public static $sent = 0;
    public static $files = 0;
    public static $text = null;

    public static function code(): int { return 199; }   // в допустимых границах 100–255
    public static function key(): string { return 'selftest'; }
    public static function title(): string { return 'Проверочный канал'; }
    public function isConfigured(): bool { return true; }
    public function mailboxId(): ?int { return null; }
    public function verify(\Illuminate\Http\Request $request): bool { return true; }
    public function receive(\Illuminate\Http\Request $request): ?array { return null; }

    public function send(Conversation $conversation, string $text, array $attachments = []): bool
    {
        self::$sent++;
        self::$files = count($attachments);
        self::$text = $text;

        return false;   // мессенджер недоступен
    }
}

// Слушатели событий ядра: на них висят уведомления сотрудникам. Приёмник обязан
// поднимать их сам, как это делает приём почты, — иначе о сообщении никто не узнает.
$events = ['created' => 0, 'replied' => 0];
\Eventy::addAction('conversation.created_by_customer', function () use (&$events) { $events['created']++; }, 20, 3);
\Eventy::addAction('conversation.customer_replied', function () use (&$events) { $events['replied']++; }, 20, 3);

$fails = 0;
$check = function ($ok, $text) use (&$fails) {
    echo($ok ? "  ok    — " : "  СБОЙ  — "), $text, PHP_EOL;
    if (!$ok) {
        $fails++;
    }
};

$code = SelftestFailingDriver::code();
$mailboxId = (int) \App\Mailbox::orderBy('id')->value('id');
$externalId = 'selftest-'.uniqid();
$created = [];

try {
    if (!$mailboxId) {
        echo "ОСТАНОВ: в системе нет ни одного ящика\n";
        exit(1);
    }

    echo "1. Приём сообщения с вложением\n";
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    $c = Intake::message($code, $mailboxId, [
        'external_id'         => $externalId,
        'name'                => 'Проверочный Клиент',
        'text'                => 'Здравствуйте, это проверка канала',
        'external_message_id' => $externalId.'-1',
        'attachments'         => [['name' => 'selftest.png', 'mime' => 'image/png', 'content' => $png]],
    ]);
    $check($c !== null, 'сообщение принято, создан диалог');
    if (!$c) {
        throw new \RuntimeException('дальше проверять нечего');
    }
    $created['conversation'] = $c->id;
    $check((int) $c->type === Conversation::TYPE_CHAT, 'диалог создан как чат, а не письмо');
    $check((int) $c->channel === $code, 'у диалога проставлен канал');

    $thread = $c->threads()->orderBy('id')->first();
    $att = $thread ? $thread->attachments()->get() : collect();
    $check(count($att) === 1, 'вложение сохранено: '.count($att));
    $check((bool) $thread->has_attachments && (bool) $c->fresh()->has_attachments,
        'скрепка зажглась и у сообщения, и у диалога');
    // Картинка должна быть видна в переписке, а не лежать файлом «скачайте и посмотрите».
    // Стиль миниатюры держится на адресе вложения: класс ядро при показе вычищает.
    $check(mb_strpos((string) $thread->fresh()->body, '<img') !== false
        && mb_strpos((string) $thread->fresh()->body, '/storage/attachment/') !== false,
        'картинка показана прямо в сообщении, по адресу вложения');
    $check($events['created'] === 1,
        'событие «клиент начал диалог» ровно один раз (было: '.$events['created'].') — уведомление без дублей');

    echo "2. Повтор того же вебхука\n";
    $again = Intake::message($code, $mailboxId, [
        'external_id'         => $externalId,
        'name'                => 'Проверочный Клиент',
        'text'                => 'Здравствуйте, это проверка канала',
        'external_message_id' => $externalId.'-1',
    ]);
    $check($again === null, 'повтор отклонён');
    $check($c->fresh()->threads()->count() === 1, 'в переписке по-прежнему одно сообщение');

    echo "3. Следующее сообщение продолжает тот же диалог\n";
    $c2 = Intake::message($code, $mailboxId, [
        'external_id'         => $externalId,
        'name'                => 'Проверочный Клиент',
        'text'                => 'И ещё вопрос',
        'external_message_id' => $externalId.'-2',
    ]);
    $check($c2 && $c2->id === $c->id, 'новый диалог не заводится, пока переписка свежая');
    $check($c->fresh()->threads()->count() === 2, 'сообщений в диалоге: '.$c->fresh()->threads()->count());
    $check($events['replied'] === 1,
        'событие «клиент ответил» ровно один раз (было: '.$events['replied'].') — уведомление без дублей');

    echo "3б. Сообщение в закрытый диалог открывает его снова\n";
    $closed = $c->fresh();
    $closed->status = Conversation::STATUS_CLOSED;
    $closed->save();
    $c3 = Intake::message($code, $mailboxId, [
        'external_id'         => $externalId,
        'name'                => 'Проверочный Клиент',
        'text'                => 'Ещё один вопрос после закрытия',
        'external_message_id' => $externalId.'-3',
    ]);
    $check($c3 && $c3->id === $c->id, 'переписка продолжилась в том же диалоге');
    $check((int) $c->fresh()->status === Conversation::STATUS_ACTIVE, 'диалог снова открыт');

    echo "3в. Сбой при приёме не блокирует повтор\n";
    // Несуществующий ящик — приём срывается. Отметка о сообщении должна сняться,
    // иначе повтор от мессенджера был бы отвергнут как дубль и сообщение пропало бы.
    try {
        Intake::message($code, 2000000000, [
            'external_id'         => $externalId.'-x',
            'name'                => 'Проверочный Клиент',
            'text'                => 'сорвётся',
            'external_message_id' => $externalId.'-4',
        ]);
    } catch (\Throwable $e) {
        // ожидаемо
    }
    $retry = Intake::message($code, $mailboxId, [
        'external_id'         => $externalId,
        'name'                => 'Проверочный Клиент',
        'text'                => 'повтор после сбоя',
        'external_message_id' => $externalId.'-4',
    ]);
    $check($retry !== null, 'повтор после сбоя принят, а не отброшен как дубль');

    echo "4. Ответ, который не удалось доставить\n";
    $reply = Thread::create($c->fresh(), Thread::TYPE_MESSAGE, 'Добрый день! Отвечаю.', [
        'user_id'     => (int) \App\User::orderBy('id')->value('id'),
        'source_via'  => Thread::PERSON_USER,
        'source_type' => Thread::SOURCE_TYPE_WEB,
    ]);
    // Ядро отдаёт ответы коллекцией, а не массивом: именно на этом отправка падала
    // в бою — цикл получал внутренности коллекции вместо сообщений.
    Outgoing::handle(SelftestFailingDriver::class, $c->fresh(), collect([$reply]));
    $check(SelftestFailingDriver::$sent === 1, 'драйвер вызван один раз (ответы пришли коллекцией)');
    $note = $c->fresh()->threads()->where('type', Thread::TYPE_NOTE)->orderBy('id', 'desc')->first();
    $check($note && mb_strpos((string) $note->body, 'не доставлен') !== false,
        'в диалоге осталась заметка о недоставленном ответе');

    echo "4б. Картинка, вставленная прямо в текст ответа, тоже уходит\n";
    // Ядро хранит её как встроенное вложение, и обычная связь attachments() её не отдаёт.
    $withImage = Thread::create($c->fresh(), Thread::TYPE_MESSAGE, '<p>Смотрите</p>', [
        'user_id'     => (int) \App\User::orderBy('id')->value('id'),
        'source_via'  => Thread::PERSON_USER,
        'source_type' => Thread::SOURCE_TYPE_WEB,
    ]);
    Attachment::create('inline.png', 'image/png', Attachment::TYPE_IMAGE, $png, null, true, $withImage->id);
    SelftestFailingDriver::$sent = 0;
    Outgoing::handle(SelftestFailingDriver::class, $c->fresh(), collect([$withImage]));
    $check(SelftestFailingDriver::$files === 1, 'встроенная картинка передана драйверу');

    echo "4в. Ответ, в котором нечего отправить, не считается доставленным\n";
    $empty = Thread::create($c->fresh(), Thread::TYPE_MESSAGE, "<p>\u{200B}</p>", [
        'user_id'     => (int) \App\User::orderBy('id')->value('id'),
        'source_via'  => Thread::PERSON_USER,
        'source_type' => Thread::SOURCE_TYPE_WEB,
    ]);
    SelftestFailingDriver::$sent = 0;
    Outgoing::handle(SelftestFailingDriver::class, $c->fresh(), collect([$empty]));
    $emptyNote = $c->fresh()->threads()->where('type', Thread::TYPE_NOTE)->orderBy('id', 'desc')->first();
    $check(SelftestFailingDriver::$sent === 0 && $emptyNote
        && mb_strpos((string) $emptyNote->body, 'нет ни текста') !== false,
        'драйвер не вызван, в диалоге заметка «нечего отправить»');

    echo "4г. Ответ уходит один раз и без прошлой переписки\n";
    // Ядро отдаёт действию всю переписку до нового ответа, от новых к старым. Отправлять
    // из неё всё подряд — значит на каждый ответ заново слать клиенту всю историю.
    $userId = (int) \App\User::orderBy('id')->value('id');
    $latest = Thread::create($c->fresh(), Thread::TYPE_MESSAGE, '<p>Самый новый ответ</p>', [
        'user_id'     => $userId,
        'source_via'  => Thread::PERSON_USER,
        'source_type' => Thread::SOURCE_TYPE_WEB,
    ]);
    $history = $c->fresh()->getThreads(null, null, [Thread::TYPE_CUSTOMER, Thread::TYPE_MESSAGE]);
    SelftestFailingDriver::$sent = 0;
    Outgoing::handle(SelftestFailingDriver::class, $c->fresh(), $history);
    $check(SelftestFailingDriver::$sent === 1 && SelftestFailingDriver::$text === 'Самый новый ответ',
        'отправлен только новый ответ из '.count($history).' сообщений переписки');
    // Раздел «Мессенджеры» отправляет сразу, а очередь ядра через 15 секунд приносит
    // тот же ответ ещё раз. Второй раз он уйти не должен.
    SelftestFailingDriver::$sent = 0;
    Outgoing::handle(SelftestFailingDriver::class, $c->fresh(), $history);
    $again = Outgoing::deliver(SelftestFailingDriver::class, $c->fresh(), $latest);
    $check(SelftestFailingDriver::$sent === 0 && !empty($again['skipped']),
        'повторная отправка того же ответа отсечена');
    // «Отменить» в почтовом окне: за 15 секунд ответ снова стал черновиком.
    $undone = Thread::create($c->fresh(), Thread::TYPE_MESSAGE, '<p>Передумал</p>', [
        'user_id'     => $userId,
        'source_via'  => Thread::PERSON_USER,
        'source_type' => Thread::SOURCE_TYPE_WEB,
    ]);
    $undone->state = Thread::STATE_DRAFT;
    $undone->save();
    SelftestFailingDriver::$sent = 0;
    Outgoing::handle(SelftestFailingDriver::class, $c->fresh(), collect([$undone]));
    $check(SelftestFailingDriver::$sent === 0, 'отменённый ответ не отправлен');

    echo "4д. Лента раздела «Мессенджеры»\n";
    $feed = Messenger::messages($c->fresh());
    $first = $feed[0] ?? null;
    $check($first && $first['dir'] === 'in' && count($first['files']) === 1 && $first['files'][0]['image']
        && mb_strpos($first['html'], '<img') === false,
        'фото клиента — миниатюрой из файлов, без дубля картинкой в тексте');
    $dirs = array_count_values(array_column($feed, 'dir'));
    $check(!empty($dirs['out']) && !empty($dirs['note']), 'ответы и заметки различаются в ленте');
    $check(!in_array((int) $undone->id, array_column($feed, 'id'), true), 'черновик в ленту не попадает');
    $chat = Messenger::chatData($c->fresh());
    $check($chat['preview'] !== '' && strpos($chat['preview'], '<') === false,
        'в списке чатов видно начало последнего сообщения: '.$chat['preview']);

    echo "4е. Почта отдельно, мессенджеры отдельно\n";
    $channelBoxes = array_values(Messenger::channelMailboxes());
    $menu = \Eventy::filter('menu.mailboxes', \App\Mailbox::all());
    $dash = \Eventy::filter('dashboard.mailboxes', \App\Mailbox::all());
    $leak = $menu->pluck('id')->merge($dash->pluck('id'))->map(function ($id) { return (int) $id; })
        ->intersect($channelBoxes)->count();
    $check($leak === 0, $channelBoxes
        ? 'ящики каналов убраны из меню «Ящик» и с панели'
        : 'каналы не подключены — скрывать нечего');

    echo "5. Чужой канал драйвер не трогает\n";
    SelftestFailingDriver::$sent = 0;
    $alien = $c->fresh();
    $alien->channel = $code + 1;
    Outgoing::handle(SelftestFailingDriver::class, $alien, [$reply]);
    $check(SelftestFailingDriver::$sent === 0, 'сообщение чужого канала пропущено');

    echo "6. Разметка ответа превращается в простой текст\n";
    $plain = Outgoing::plainText('<p>Добрый день!</p><br>Счёт на <b>5&nbsp;000</b> руб.');
    $check(strpos($plain, '<') === false && mb_strpos($plain, 'Счёт') !== false,
        'теги убраны, текст читается: '.mb_substr($plain, 0, 60));
    // Ответ из одного вложения: ядро требует непустой текст, и в поле остаётся
    // неразрывный пробел. В мессенджер должен уйти только файл, без пустого сообщения.
    $check(Outgoing::plainText('<p>&nbsp;</p>') === '', 'ответ без текста не уходит пустым сообщением');
    $check(Outgoing::plainText("<p>\u{200B}</p>") === '', 'невидимый символ ответа-одним-файлом не уходит текстом');
    // Обрезка пробелов по байтам портила кириллицу: 0xA0 — хвост «Р», 0xC2 — начало «ёлочки».
    $check(Outgoing::plainText('ДОГОВОР') === 'ДОГОВОР', 'слово на «Р» не портится: '.Outgoing::plainText('ДОГОВОР'));
    $check(Outgoing::plainText('«Привет»') === '«Привет»', 'ёлочки по краям не портятся: '.Outgoing::plainText('«Привет»'));
    $check(Outgoing::plainText('😀') === '😀', 'смайлик без текста уходит как есть');
} catch (\Throwable $e) {
    echo "  СБОЙ  — исключение: ", mb_substr($e->getMessage(), 0, 200), PHP_EOL;
    $fails++;
}

echo "7. Уборка за собой\n";
try {
    // Все диалоги проверочного канала, включая недоделанные после сбоя приёма.
    $mailboxes = [];
    foreach (Conversation::where('channel', $code)->get() as $conv) {
        $mailboxes[$conv->mailbox_id] = true;
        foreach ($conv->threads as $t) {
            // Все вложения, и встроенные тоже: связь attachments() их не отдаёт.
            foreach (Attachment::where('thread_id', $t->id)->get() as $a) {
                $a->delete();
            }
            $t->delete();
        }
        $conv->forceDelete();
    }
    foreach (array_keys($mailboxes) as $id) {
        optional(\App\Mailbox::find($id))->updateFoldersCounters();
    }
    DB::table('channel_messages')->where('channel', $code)->delete();
    // Первый канал клиента ядро хранит в его карточке, а не в таблице связей,
    // поэтому ищем в обоих местах — иначе проверочные клиенты копились бы в базе.
    $ids = array_unique(array_merge(
        DB::table('customers')->where('channel', $code)->pluck('id')->all(),
        DB::table('customer_channel')->where('channel', $code)->pluck('customer_id')->all()
    ));
    DB::table('customer_channel')->where('channel', $code)->delete();
    DB::table('customers')->whereIn('id', $ids)->delete();
    $left = Conversation::where('channel', $code)->count() + DB::table('customers')->where('channel', $code)->count();
    $check($left === 0, 'проверочные данные удалены, осталось: '.$left);
} catch (\Throwable $e) {
    echo "  СБОЙ  — уборка: ", mb_substr($e->getMessage(), 0, 200), PHP_EOL;
    $fails++;
}

echo $fails ? "\nИтог: сбоев {$fails}\n" : "\nИтог: всё сошлось\n";
exit($fails ? 1 : 0);
