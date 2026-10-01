<?php

namespace Modules\MailAssistant\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\MailAssistant\Services\Assistant;
use Modules\MailAssistant\Services\Llm\LlmException;
use Modules\MailAssistant\Services\Llm\LlmFactory;
use Modules\MailAssistant\Services\Settings;

class AssistantController extends Controller
{
    public function index(Request $request)
    {
        $data = $this->base();
        if (!$data['enabled']) {
            return view('mailassistant::index', $data);
        }

        $period = $request->get('period');
        if (in_array($period, ['day', 'week'], true)) {
            $data['period'] = $period;
            try {
                $data['summary'] = $this->assistant()->summaryCached($period);
            } catch (LlmException $e) {
                $data['error'] = $e->getMessage();
            }
        }

        return view('mailassistant::index', $data);
    }

    public function ask(Request $request)
    {
        $data = $this->base();
        if (!$data['enabled']) {
            return redirect()->route('mailassistant.index');
        }

        $question = mb_substr(trim((string) $request->input('question')), 0, 1000);
        $data['question'] = $question;
        if ($question !== '') {
            try {
                $data['answer'] = $this->assistant()->ask($question);
            } catch (LlmException $e) {
                $data['error'] = $e->getMessage();
            }
        }

        return view('mailassistant::index', $data);
    }

    private function assistant(): Assistant
    {
        return new Assistant(LlmFactory::make(), auth()->user());
    }

    private function base(): array
    {
        $user = auth()->user();
        $data = [
            'enabled'   => Settings::isEnabled(),
            'isAdmin'   => $user->isAdmin(),
            'attention' => [],
            'pending'   => 0,
            'period'    => null,
            'summary'   => null,
            'question'  => '',
            'answer'    => null,
            'error'     => null,
        ];
        if ($data['enabled']) {
            // Эти два блока считаются без модели и видны всегда.
            $assistant = $this->assistant();
            $data['attention'] = $assistant->attention();
            $data['pending'] = $assistant->pendingCount();
        }

        return $data;
    }
}
