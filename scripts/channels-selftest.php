<?php
/**
 * Самопроверка основы каналов: приём сообщения, защита от повторов, вложения,
 * продолжение диалога и поведение при неудачной отправке.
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
use Modules\Channels\Services\Outgoing;

/** Проверочный драйвер: отправка всегда не удаётся — это и проверяем. */
class SelftestFailingDriver implements ChannelDriver
{
    public static $sent = 0;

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

        return false;   // мессенджер недоступен
    }
}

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
    $check(mb_strpos((string) $thread->fresh()->body, '<img') !== false,
        'картинка показана прямо в сообщении');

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
} catch (\Throwable $e) {
    echo "  СБОЙ  — исключение: ", mb_substr($e->getMessage(), 0, 200), PHP_EOL;
    $fails++;
}

echo "7. Уборка за собой\n";
try {
    if (!empty($created['conversation'])) {
        $conv = Conversation::find($created['conversation']);
        if ($conv) {
            foreach ($conv->threads as $t) {
                foreach ($t->attachments()->get() as $a) {
                    $a->delete();
                }
                $t->delete();
            }
            $mailbox = $conv->mailbox;
            $conv->forceDelete();
            if ($mailbox) {
                $mailbox->updateFoldersCounters();
            }
        }
    }
    DB::table('channel_messages')->where('channel', $code)->delete();
    $ids = DB::table('customer_channel')->where('channel', $code)->pluck('customer_id')->all();
    DB::table('customer_channel')->where('channel', $code)->delete();
    foreach ($ids as $id) {
        DB::table('customers')->where('id', $id)->delete();
    }
    echo "  ok    — проверочные данные удалены\n";
} catch (\Throwable $e) {
    echo "  СБОЙ  — уборка: ", mb_substr($e->getMessage(), 0, 200), PHP_EOL;
    $fails++;
}

echo $fails ? "\nИтог: сбоев {$fails}\n" : "\nИтог: всё сошлось\n";
exit($fails ? 1 : 0);
