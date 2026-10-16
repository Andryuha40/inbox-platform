<?php

namespace Modules\Channels\Services;

use App\Thread;

/**
 * Отправка ответа сотрудника обратно в канал.
 *
 * Ядро для диалогов-чатов не шлёт писем: когда сотрудник отвечает, оно поднимает
 * действие chat_conversation.send_reply. Драйверу остаётся подписаться одной строкой
 * в своём провайдере:
 *
 *     \Modules\Channels\Services\Outgoing::listen(\Modules\Telegram\TelegramDriver::class);
 *
 * Здесь же решается то, что иначе каждый драйвер решал бы по-своему и забывал:
 * отбор нужных сообщений, превращение разметки в простой текст и — главное —
 * что делать, когда отправить не удалось.
 */
class Outgoing
{
    public static function listen(string $driverClass): void
    {
        \Eventy::addAction('chat_conversation.send_reply', function ($conversation, $threads, $customer = null) use ($driverClass) {
            self::handle($driverClass, $conversation, $threads);
        }, 20, 3);
    }

    /**
     * Ответ из почтового окна диалога: ядро поднимает действие через 15 секунд
     * (время на «Отменить»).
     *
     * Ядро отдаёт не один ответ, а всю переписку до него — сообщения клиента и все
     * прежние ответы сотрудников, от новых к старым. Отправлять из этого списка всё,
     * что похоже на ответ, — значит на каждый новый ответ заново слать клиенту всю
     * историю. Нужен ровно один: самый новый, ради которого действие и поднято.
     */
    public static function handle(string $driverClass, $conversation, $threads): void
    {
        if (!$conversation || !class_exists($driverClass)) {
            return;
        }
        // На одно действие подписаны все установленные драйверы: каждый берёт своё.
        if ((int) $conversation->channel !== (int) $driverClass::code()) {
            return;
        }

        // Самый новый ответ — по номеру, а не по месту в списке: ядро сортирует по времени,
        // и у сообщений одной секунды порядок не определён.
        $latest = null;
        foreach (self::listOf($threads) as $item) {
            if (is_object($item) && !empty($item->id) && (int) ($item->type ?? 0) === Thread::TYPE_MESSAGE
                && (!$latest || (int) $item->id > (int) $latest->id)) {
                $latest = $item;
            }
        }
        if (!$latest) {
            return;
        }
        // Берём сообщение из базы заново: за 15 секунд сотрудник мог нажать «Отменить» —
        // тогда сообщения уже нет или оно снова черновик, и отправлять нечего.
        $thread = Thread::find($latest->id);
        if (!$thread || (int) $thread->state !== Thread::STATE_PUBLISHED) {
            return;
        }

        self::deliver($driverClass, $conversation, $thread);
    }

    /**
     * Отправить одно сообщение сотрудника в канал — сразу, без ожидания.
     *
     * Сюда приходят и раздел «Мессенджеры» (отправка сразу по нажатию), и почтовое окно
     * диалога (через 15 секунд). Одно и то же сообщение может прийти обоими путями:
     * ответ из раздела ядро тоже поставит в очередь. Поэтому сообщение сначала
     * занимается в channel_messages — отправит только первый, второй увидит отметку.
     *
     * @return array ['sent' => bool, 'error' => string]; 'skipped' => true — уже отправлено
     */
    public static function deliver(string $driverClass, $conversation, $thread): array
    {
        if ((int) $thread->type !== Thread::TYPE_MESSAGE) {
            // Заметки для коллег и сообщения клиента клиенту не отправляются.
            return ['sent' => false, 'error' => '', 'skipped' => true];
        }
        if (!self::claim((int) $driverClass::code(), $thread)) {
            return ['sent' => false, 'error' => '', 'skipped' => true];
        }

        $text = self::plainText((string) $thread->body);
        $files = self::filesOf($thread);
        $error = '';
        if ($text === '' && !$files) {
            // Отправлять нечего: ни текста, ни файла. Раньше это молча считалось
            // успехом, и сотрудник был уверен, что клиент получил ответ.
            $sent = false;
            $error = 'в ответе нет ни текста, ни файла';
        } else {
            try {
                $sent = (bool) (new $driverClass())->send($conversation, $text, $files);
                if (!$sent) {
                    $error = 'мессенджер не принял сообщение';
                }
            } catch (\Throwable $e) {
                $sent = false;
                $error = $e->getMessage();
                \Log::error('[channels] отправка в канал '.$driverClass::key().': '.$e->getMessage());
            }
        }
        if (!$sent) {
            // Молчаливая потеря ответа — худшее, что может случиться: сотрудник
            // уверен, что клиент прочитал. Поэтому неудача видна прямо в диалоге.
            self::note($conversation, $thread, $driverClass::title(), $error);
        }

        return ['sent' => $sent, 'error' => $error];
    }

    /**
     * Занять сообщение для отправки. Уникальный индекс channel_messages пускает только
     * первого: второй путь (очередь ядра после раздела «Мессенджеры») получает отказ.
     * Таблицы нет (миграция не применена) — отправляем без защиты: лучше редкий дубль,
     * чем неотправленный ответ.
     */
    private static function claim(int $channelCode, $thread): bool
    {
        try {
            \DB::table('channel_messages')->insert([
                'channel'         => $channelCode,
                'external_id'     => 'out:'.$thread->id,
                'thread_id'       => $thread->id,
                'conversation_id' => $thread->conversation_id,
                'created_at'      => now(),
            ]);

            return true;
        } catch (\Illuminate\Database\QueryException $e) {
            if ((string) $e->getCode() === '23000') {
                return false;
            }
            \Log::error('[channels] отметка отправки: '.$e->getMessage());

            return true;
        } catch (\Throwable $e) {
            \Log::error('[channels] отметка отправки: '.$e->getMessage());

            return true;
        }
    }

    /**
     * Ядро отдаёт ответы коллекцией, а не массивом. Приведение коллекции к массиву
     * через (array) возвращает её внутреннее устройство, а не элементы: цикл получал
     * один массив вместо сообщений и падал на обращении к его свойствам — ответ не
     * уходил и даже заметки об этом не оставалось.
     */
    private static function listOf($threads): array
    {
        if ($threads instanceof \Illuminate\Support\Collection) {
            return $threads->all();
        }
        if (is_array($threads)) {
            return $threads;
        }

        return $threads ? [$threads] : [];
    }

    /**
     * Все файлы ответа — и прикреплённые, и вставленные прямо в текст.
     *
     * Ядро хранит картинку, вставленную в редактор, как «встроенное» вложение, и обычная
     * связь attachments() её не отдаёт. Брать только прикреплённые — значит молча терять
     * картинку, которую сотрудник видел у себя в ответе.
     */
    private static function filesOf($thread): array
    {
        try {
            return \App\Attachment::where('thread_id', $thread->id)->orderBy('id')->get()->all();
        } catch (\Throwable $e) {
            \Log::error('[channels] вложения ответа: '.$e->getMessage());

            return [];
        }
    }

    /** Разметка ответа превращается в простой текст: мессенджеры HTML не показывают. */
    public static function plainText(string $html): string
    {
        $text = preg_replace('~<br\s*/?>~i', "\n", $html);
        $text = preg_replace('~</(p|div|li|tr)>~i', "\n", $text);
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // Символ нулевой ширины кладёт интерфейс в ответ из одного файла: проверка ядра
        // требует непустой текст. В мессенджер он уйти не должен.
        $text = str_replace(["\u{200B}", "\u{FEFF}"], '', $text);
        $text = preg_replace("/\n{3,}/", "\n\n", $text);

        // Обрезка по символам, а не по байтам. trim() со списком "\xC2\xA0" снимает
        // байты по отдельности и портит кириллицу: 0xA0 — хвост буквы «Р», 0xC2 —
        // начало «ёлочки». Регулярное выражение с /u работает с символами целиком.
        return (string) preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $text);
    }

    private static function note($conversation, $thread, string $channel, string $error): void
    {
        $reason = trim($error) !== '' ? ' Причина: '.mb_substr($error, 0, 200) : '';
        $body = e('Ответ не доставлен в '.$channel.'.'.$reason
            .' Сообщение осталось в диалоге, клиент его не получил.');

        try {
            Thread::create($conversation, Thread::TYPE_NOTE, $body, [
                'user_id'     => $thread->created_by_user_id ?: $conversation->user_id,
                'source_via'  => Thread::PERSON_USER,
                'source_type' => Thread::SOURCE_TYPE_WEB,
            ]);
            $conversation->updateFolder();
            $conversation->save();
        } catch (\Throwable $e) {
            \Log::error('[channels] заметка о неудачной отправке: '.$e->getMessage());
        }
    }
}
