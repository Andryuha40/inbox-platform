<?php

namespace Modules\MailAssistant\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\MailAssistant\Services\CallLog;
use Modules\MailAssistant\Services\Llm\LlmException;
use Modules\MailAssistant\Services\Llm\LlmFactory;
use Modules\MailAssistant\Services\Settings;

/**
 * Настройки подключения к модели. Здесь же меняется провайдер и модель —
 * без правки кода и перезапуска.
 */
class SettingsController extends Controller
{
    public function show()
    {
        $this->guard();

        $values = [];
        foreach (Settings::fields() as $f) {
            $values[$f] = Settings::get($f);
        }
        // Первый заход: подставляем пресет OpenAI, чтобы форма не была пустой.
        if ($values['provider'] === '') {
            $preset = Settings::presets()['openai'];
            unset($preset['label']);
            $values = array_merge($values, $preset, ['provider' => 'openai', 'timeout' => '60']);
        }

        return view('mailassistant::settings', [
            'values'  => $values,
            'presets' => Settings::presets(),
            'hasKey'  => Settings::hasApiKey(),
            'stats'   => $this->stats(),
        ]);
    }

    public function save(Request $request)
    {
        $this->guard();

        // Прокси проверяем до сохранения: кривой адрес молча сломал бы все запросы к модели.
        $proxy = trim((string) $request->input('proxy', ''));
        if (!Settings::isValidProxy($proxy)) {
            \Session::flash('flash_error_floating',
                'Настройки не сохранены: адрес прокси нужен в виде http://хост:порт или socks5://хост:порт.');

            return redirect()->route('mailassistant.settings');
        }

        foreach (Settings::fields() as $f) {
            $v = trim((string) $request->input($f, ''));
            if ($f === 'enabled' || $f === 'strict_schema') {
                $v = $request->filled($f) ? '1' : '0';
            }
            if ($f === 'timeout') {
                $v = (string) max(5, min(300, (int) $v ?: 60));
            }
            if ($f === 'company_profile') {
                $v = mb_substr($v, 0, 2000);
            }
            Settings::set($f, $v);
        }

        // Пустое поле ключа — оставить прежний ключ; стереть — отдельной галочкой.
        $key = trim((string) $request->input('api_key', ''));
        if ($key !== '') {
            Settings::setApiKey($key);
        } elseif ($request->filled('clear_key')) {
            Settings::setApiKey('');
        }

        \Session::flash('flash_success_floating', 'Настройки сохранены');

        return redirect()->route('mailassistant.settings');
    }

    public function test()
    {
        $this->guard();

        try {
            $r = LlmFactory::make()->complete('Отвечай одним словом.', 'Скажи слово: работает', ['max_tokens' => 20]);
            CallLog::ok('test', 'test-v1', $r, auth()->id());
            \Session::flash('flash_success_floating',
                'Модель ответила: «'.mb_substr(trim($r->text), 0, 100).'» — '.$r->model.', '.$r->durationMs.' мс');
        } catch (LlmException $e) {
            CallLog::error('test', 'test-v1', $e, auth()->id());
            \Session::flash('flash_error_floating', 'Проверка не прошла: '.$e->getMessage());
        }

        return redirect()->route('mailassistant.settings');
    }

    private function guard()
    {
        $user = auth()->user();
        if (!$user || !$user->isAdmin()) {
            abort(403);
        }
    }

    /** Расход за 30 дней по моделям — чтобы видеть цену смены модели. */
    private function stats(): array
    {
        return \DB::table('mailassistant_calls')
            ->where('created_at', '>=', now()->subDays(30))
            ->groupBy('model')
            ->select('model',
                \DB::raw('COUNT(*) AS calls'),
                \DB::raw('SUM(prompt_tokens) AS prompt_tokens'),
                \DB::raw('SUM(completion_tokens) AS completion_tokens'),
                \DB::raw("SUM(CASE WHEN status = 'error' THEN 1 ELSE 0 END) AS errors"))
            ->get()
            ->all();
    }
}
