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

    public static function handle(string $driverClass, $conversation, $threads): void
    {
        if (!$conversation || !class_exists($driverClass)) {
            return;
        }
        // На одно действие подписаны все установленные драйверы: каждый берёт своё.
        if ((int) $conversation->channel !== (int) $driverClass::code()) {
            return;
        }

        $driver = new $driverClass();
        // Ядро отдаёт сообщения от новых к старым, а в чате порядок важен.
        foreach (array_reverse(self::listOf($threads)) as $thread) {
            if (!is_object($thread) || !isset($thread->type)) {
                continue;
            }
            if ((int) $thread->type !== Thread::TYPE_MESSAGE) {
                continue;   // заметки для коллег клиенту не отправляются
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
                    $sent = (bool) $driver->send($conversation, $text, $files);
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
