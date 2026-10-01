<?php

namespace Modules\MailAssistant\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\MailAssistant\Services\Assistant;
use Modules\MailAssistant\Services\ChatHistory;
use Modules\MailAssistant\Services\Llm\LlmException;
use Modules\MailAssistant\Services\Llm\LlmFactory;
use Modules\MailAssistant\Services\Settings;

/**
 * JSON для панели помощника на страницах с ящиками.
 *
 * Тот же Assistant, что и у отдельной страницы, — меняется только способ показа.
 * Ответ всегда 200: либо {title, note, html, time}, либо {error}. HTML уже безопасен —
 * его собирает Assistant::render() или Blade с экранированием.
 *
 * Удачный ответ попадает в историю переписки сотрудника ([[ChatHistory]]): панель
 * показывает её при следующем открытии страницы. Ошибки в историю не пишем —
 * в разговоре от них пользы нет.
 */
class DockController extends Controller
{
    public function summary(Request $request)
    {
        $period = $request->input('period') === 'week' ? 'week' : 'day';
        $prompt = $period === 'week' ? 'Сводка за неделю' : 'Сводка за день';

        return $this->respond($request, $prompt, function (Assistant $a) use ($period, $prompt) {
            $title = $prompt.' — '.$a->scopeLabel();
            $s = $a->summaryCached($period);
            if ($s['count'] == 0) {
                return ['title' => $title, 'note' => '', 'html' => e('За этот период разобранных сообщений нет.')];
            }
            $note = 'сообщений: '.$s['count'].', составлена в '.$s['generated_at']
                .(!empty($s['truncated']) ? ', оборвана по лимиту длины' : '');

            return ['title' => $title, 'note' => $note, 'html' => $s['html']];
        });
    }

    public function ask(Request $request)
    {
        $question = mb_substr(trim((string) $request->input('question')), 0, 1000);
        if ($question === '') {
            return response()->json(['error' => 'Напишите вопрос.']);
        }

        return $this->respond($request, $question, function (Assistant $a) use ($question) {
            $r = $a->ask($question);
            if (($r['want'] ?? '') === 'обзор') {
                // Широкий вопрос: искали не по словам, а смотрели всё — так и подписываем.
                $note = 'обзор по всем доступным ящикам за '.$r['days'].' дн., сообщений: '.$r['found'];
            } else {
                $note = !empty($r['keywords'])
                    ? 'искал: '.implode(', ', $r['keywords'])
                        .(!empty($r['want']) ? ', нужно: '.$r['want'] : '')
                        .', за '.$r['days'].' дн., найдено: '.$r['found']
                    : '';
            }

            return ['title' => 'Ответ — '.$a->scopeLabel(), 'note' => $note, 'html' => $r['html']];
        });
    }

    /** Список «стоит открыть» — без модели, по готовым пометкам. */
    public function attention(Request $request)
    {
        return $this->respond($request, 'Стоит открыть', function (Assistant $a) {
            return [
                'title' => 'Стоит открыть — '.$a->scopeLabel(),
                'note'  => '',
                'html'  => view('mailassistant::partials.attention_list', ['attention' => $a->attention()])->render(),
            ];
        });
    }

    /** Очистка истории — только своей. */
    public function clear()
    {
        return response()->json(['ok' => ChatHistory::clear(auth()->id())]);
    }

    private function respond(Request $request, $prompt, callable $fn)
    {
        if (!Settings::isEnabled()) {
            return response()->json(['error' => 'Помощник выключен или не настроен.']);
        }
        // Доступ к ящику проверяет Assistant: чужой ящик даёт пустую выборку.
        $mailboxId = (int) $request->input('mailbox_id') ?: null;
        $assistant = new Assistant(LlmFactory::make(), auth()->user(), $mailboxId);

        try {
            $answer = $fn($assistant);
        } catch (LlmException $e) {
            return response()->json(['error' => 'Модель не ответила: '.$e->getMessage()]);
        }

        $answer['time'] = ChatHistory::add(auth()->id(), $mailboxId, $prompt, $answer);

        return response()->json($answer);
    }
}
