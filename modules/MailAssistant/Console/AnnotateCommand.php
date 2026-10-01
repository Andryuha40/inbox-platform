<?php

namespace Modules\MailAssistant\Console;

use Illuminate\Console\Command;
use Modules\MailAssistant\Services\Annotator;
use Modules\MailAssistant\Services\Llm\LlmException;
use Modules\MailAssistant\Services\Llm\LlmFactory;
use Modules\MailAssistant\Services\Settings;

/**
 * Фоновый разбор новых писем. Запускается планировщиком FreeScout раз в 5 минут,
 * отдельно от приёма почты: если модель недоступна, письма всё равно приходят.
 */
class AnnotateCommand extends Command
{
    protected $signature = 'mailassistant:annotate
        {--days=3 : За сколько последних дней брать неразобранные письма}
        {--limit=30 : Сколько писем разобрать за один запуск}';

    protected $description = 'Разбор новых входящих писем языковой моделью: суть, факты, сигнал «стоит открыть»';

    public function handle()
    {
        if (!Settings::isEnabled()) {
            $this->line('Модуль выключен или не настроен — пропускаю.');

            return 0;
        }

        $threads = Annotator::pendingThreads((int) $this->option('days'), (int) $this->option('limit'));
        $annotator = new Annotator(LlmFactory::make());
        $done = 0;

        foreach ($threads as $thread) {
            try {
                $annotator->annotate($thread);
                $done++;
            } catch (LlmException $e) {
                // Провайдер недоступен или отверг запрос: следующие письма упадут так же.
                // Они останутся неразобранными и возьмутся следующим запуском.
                $this->error('Остановлено: '.$e->getMessage());
                break;
            }
        }

        $this->info("Разобрано писем: {$done} из {$threads->count()}");

        return 0;
    }
}
