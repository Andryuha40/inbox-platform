<?php

namespace Modules\Broadcasts\Console;

use Illuminate\Console\Command;
use Modules\Broadcasts\Services\Sender;

/** Очередная порция идущих рассылок. Запускается планировщиком раз в минуту. */
class SendBroadcasts extends Command
{
    protected $signature = 'broadcasts:send';

    protected $description = 'Отправить очередную порцию идущих рассылок';

    public function handle()
    {
        Sender::tick();
    }
}
