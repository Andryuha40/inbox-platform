<?php

namespace Modules\Broadcasts\Services;

use App\Customer;
use App\Mailbox;
use Illuminate\Support\Facades\DB;
use Modules\Broadcasts\Mail\BroadcastMail;
use Modules\Channels\Contracts\StartsChats;
use Modules\Channels\Services\ChannelRegistry;
use Modules\Channels\Services\Intake;
use Modules\Channels\Services\Outgoing;

/**
 * Отправка рассылки.
 *
 * При запуске для каждого получателя заводится строка отправки (broadcast_deliveries) —
 * снимок: кто получит, по какому каналу, а кто пропущен и почему. Дальше раз в минуту
 * планировщик отправляет очередную порцию: почту — не быстрее заданного числа писем
 * в минуту (почта хостинга ограничивает отправку в час), Telegram — до 60 сообщений.
 * Перезапуск сервера посреди рассылки ничего не дублирует: каждая строка отправляется
 * один раз, а оборванная на полуслове помечается «прервано», а не уходит повторно.
 */
class Sender
{
    /** Сообщений в Telegram за минуту: с большим запасом от ограничений Telegram. */
    const TELEGRAM_PER_MINUTE = 60;

    /** Строка «уходит» дольше этого — отправка оборвалась, исход неизвестен. */
    const STUCK_MINUTES = 15;

    /**
     * Причины, по которым Telegram велит остановиться: продолжать — значит получить
     * блокировку аккаунта. Рассылка встаёт на паузу сама, с объяснением.
     */
    const STOP_CODES = ['flood_wait', 'peer_flood', 'session_expired'];

    /**
     * Кому и как уйдёт рассылка — без записи в базу (для предпросмотра) или с записью.
     *
     * @return array ['email' => [...], 'telegram' => [...]] — строки с target, name, status, error
     */
    public static function plan($broadcast): array
    {
        $contacts = DB::table('broadcast_contacts')->where('list_id', $broadcast->list_id)->orderBy('id')->get();
        $account = $broadcast->account_id ? ChannelRegistry::account((int) $broadcast->account_id) : null;
        $known = $account ? DB::table('channel_contacts')->where('account_id', $account->id)->get() : collect();
        $reachable = $known->keyBy('customer_id');
        // По @имени: человек мог писать этому подключению, а в список попасть только именем.
        $byUsername = $known->filter(function ($k) {
            return (string) $k->username !== '';
        })->keyBy('username');
        // Личный аккаунт пишет и тем, кто ему не писал: найдёт по @имени или номеру.
        $starts = $account && self::startsChats($account);
        $emailOut = DB::table('broadcast_optouts')->where('kind', 'email')->pluck('value')->flip()->all();
        $tgOut = DB::table('broadcast_optouts')->where('kind', 'telegram')->pluck('value')->flip()->all();

        $plan = ['email' => [], 'telegram' => []];
        $seen = ['email' => [], 'telegram' => []];
        foreach ($contacts as $c) {
            if ($broadcast->send_email) {
                $row = ['contact_id' => $c->id, 'name' => $c->name, 'target' => (string) $c->email, 'status' => 'pending', 'error' => null];
                if (!$c->email) {
                    $row['status'] = 'skipped';
                    $row['error'] = 'нет адреса почты';
                    $row['target'] = 'contact:'.$c->id;
                } elseif (isset($emailOut[mb_strtolower($c->email)])) {
                    $row['status'] = 'skipped';
                    $row['error'] = 'отписался от рассылок';
                }
                if (!isset($seen['email'][$row['target']])) {
                    $plan['email'][] = $row;
                    $seen['email'][$row['target']] = true;
                }
            }
            if ($broadcast->send_telegram) {
                $contact = $c->customer_id ? $reachable->get($c->customer_id) : null;
                if (!$contact && $c->tg_username) {
                    $contact = $byUsername->get(mb_strtolower($c->tg_username));
                }
                $phone = (string) ($c->phone ?? '');
                $row = ['contact_id' => $c->id, 'name' => $c->name,
                        'target' => 'customer:'.(int) ($contact ? $contact->customer_id : $c->customer_id),
                        'status' => 'pending', 'error' => null];
                if (!$account) {
                    $row['status'] = 'skipped';
                    $row['error'] = 'не выбран бот или аккаунт';
                } elseif (!$contact && $starts && ($c->tg_username || $phone !== '')) {
                    // Найдётся при отправке: личный аккаунт ищет по @имени, иначе по номеру.
                    $row['target'] = 'tg:'.($c->tg_username ? '@'.$c->tg_username : '+'.$phone);
                } elseif (!$contact) {
                    $row['status'] = 'skipped';
                    $row['error'] = $starts ? 'нет Telegram — ни @имени, ни телефона'
                        : ($c->tg_username || $c->customer_id || $phone !== ''
                            ? 'не писал этому боту — бот не может написать первым'
                            : 'нет Telegram');
                } elseif ($contact->blocked_at) {
                    $row['status'] = 'skipped';
                    $row['error'] = $starts ? 'заблокировал аккаунт' : 'заблокировал бота';
                } elseif (isset($tgOut[(string) $contact->customer_id])) {
                    $row['status'] = 'skipped';
                    $row['error'] = 'отписался (/stop)';
                }
                if ($row['status'] === 'skipped' && !$contact) {
                    $row['target'] = 'contact:'.$c->id;
                }
                if (!isset($seen['telegram'][$row['target']])) {
                    $plan['telegram'][] = $row;
                    $seen['telegram'][$row['target']] = true;
                }
            }
        }

        return $plan;
    }

    /** Сводка плана: сколько получат, сколько пропущено и по каким причинам. */
    public static function summary(array $plan): array
    {
        $out = [];
        foreach ($plan as $channel => $rows) {
            $reasons = [];
            $ok = 0;
            foreach ($rows as $r) {
                if ($r['status'] === 'pending') {
                    $ok++;
                } else {
                    $reasons[$r['error']] = ($reasons[$r['error']] ?? 0) + 1;
                }
            }
            $out[$channel] = ['ok' => $ok, 'skipped' => $reasons];
        }

        return $out;
    }

    /** Запуск: снимок получателей в строки отправки. Повторный запуск не задваивает. */
    public static function start($broadcast): void
    {
        DB::transaction(function () use ($broadcast) {
            foreach (self::plan($broadcast) as $channel => $rows) {
                foreach ($rows as $r) {
                    $exists = DB::table('broadcast_deliveries')->where('broadcast_id', $broadcast->id)
                        ->where('channel', $channel)->where('target', $r['target'])->exists();
                    if ($exists) {
                        continue;
                    }
                    DB::table('broadcast_deliveries')->insert([
                        'broadcast_id' => $broadcast->id,
                        'contact_id'   => $r['contact_id'],
                        'channel'      => $channel,
                        'target'       => mb_substr($r['target'], 0, 191),
                        'name'         => $r['name'] ? mb_substr($r['name'], 0, 191) : null,
                        'status'       => $r['status'],
                        'error'        => $r['error'],
                        'created_at'   => now(),
                        'updated_at'   => now(),
                    ]);
                }
            }
            DB::table('broadcasts')->where('id', $broadcast->id)->update([
                'status'       => 'running',
                'pause_reason' => null,
                'started_at'   => $broadcast->started_at ?: now(),
                'finished_at' => null,
                'updated_at'  => now(),
            ]);
        });
    }

    /** Порция для всех идущих рассылок — её зовёт планировщик раз в минуту. */
    public static function tick(): void
    {
        // Оборвавшиеся на полуслове: исход неизвестен, повторять нельзя — письмо могло уйти.
        DB::table('broadcast_deliveries')->where('status', 'sending')
            ->where('claimed_at', '<', now()->subMinutes(self::STUCK_MINUTES))
            ->update(['status' => 'failed', 'error' => 'отправка прервалась — неизвестно, дошло ли', 'updated_at' => now()]);

        foreach (DB::table('broadcasts')->where('status', 'running')->orderBy('id')->get() as $b) {
            try {
                if ($b->send_email) {
                    self::sendEmails($b, max(1, (int) $b->email_rate));
                }
                if ($b->send_telegram) {
                    $account = $b->account_id ? ChannelRegistry::account((int) $b->account_id) : null;
                    // Личный аккаунт — медленно: Telegram блокирует аккаунты, которые пишут
                    // многим подряд. Бот — до 60 в минуту.
                    $limit = $account && self::startsChats($account)
                        ? max(1, (int) ChannelRegistry::classes()[$account->driver]::newChatsPerMinute())
                        : self::TELEGRAM_PER_MINUTE;
                    self::sendTelegram($b, $limit);
                }
                self::finishIfDone($b);
            } catch (\Throwable $e) {
                \Log::error('[broadcasts] рассылка '.$b->id.': '.$e->getMessage());
            }
        }
    }

    /** Занять порцию строк: только тех, что ещё ждут, — второй запуск их уже не возьмёт. */
    private static function claim($b, string $channel, int $limit): array
    {
        $ids = DB::table('broadcast_deliveries')->where('broadcast_id', $b->id)->where('channel', $channel)
            ->where('status', 'pending')->orderBy('id')->limit($limit)->pluck('id')->all();
        if (!$ids) {
            return [];
        }
        $token = now()->format('Y-m-d H:i:s.u');
        DB::table('broadcast_deliveries')->whereIn('id', $ids)->where('status', 'pending')
            ->update(['status' => 'sending', 'claimed_at' => now(), 'error' => $token, 'updated_at' => now()]);

        return DB::table('broadcast_deliveries')->whereIn('id', $ids)->where('status', 'sending')
            ->where('error', $token)->get()->all();
    }

    private static function sendEmails($b, int $limit): void
    {
        $mailbox = Mailbox::find($b->mailbox_id);
        $rows = self::claim($b, 'email', $limit);
        if (!$rows) {
            return;
        }
        if (!$mailbox) {
            self::fail(array_column($rows, 'id'), 'ящик отправителя удалён');

            return;
        }
        \MailHelper::setMailDriver($mailbox);
        $account = $b->account_id ? ChannelRegistry::account((int) $b->account_id) : null;
        $files = EmailContent::files($b);
        foreach ($rows as $row) {
            $contact = $row->contact_id ? DB::table('broadcast_contacts')->where('id', $row->contact_id)->first() : null;
            // Отписаться могли уже после запуска — проверяем перед каждым письмом.
            if (Contacts::isOptedOut('email', $row->target)) {
                self::mark($row->id, 'skipped', 'отписался от рассылок');
                continue;
            }
            try {
                $vars = Placeholders::forContact($contact, $account);
                $mail = new BroadcastMail($mailbox, Placeholders::apply((string) $b->subject, $vars, false),
                    self::emailBody($b, $vars), $contact ? Placeholders::unsubscribeUrl($contact) : '',
                    (string) ($b->email_format ?: EmailContent::FORMAT_TEXT), $files);
                \Mail::to([['name' => (string) $row->name, 'email' => $row->target]])->send($mail);
                if (\Mail::failures()) {
                    self::mark($row->id, 'failed', 'почтовый сервер не принял письмо');
                } else {
                    self::mark($row->id, 'sent');
                }
            } catch (\Throwable $e) {
                self::mark($row->id, 'failed', mb_substr($e->getMessage(), 0, 300));
                \Log::error('[broadcasts] письмо '.$row->target.': '.$e->getMessage());
            }
        }
    }

    private static function sendTelegram($b, int $limit): void
    {
        $rows = self::claim($b, 'telegram', $limit);
        if (!$rows) {
            return;
        }
        $account = $b->account_id ? ChannelRegistry::account((int) $b->account_id) : null;
        $driver = $account ? ChannelRegistry::driverFor($account) : null;
        if (!$account || !$driver || !$account->mailbox_id) {
            self::fail(array_column($rows, 'id'), 'бот или аккаунт рассылки отключён или удалён');

            return;
        }
        $slow = $driver instanceof StartsChats;
        // Картинку читаем один раз на порцию, а не на каждого получателя.
        $image = self::image($b);
        foreach ($rows as $i => $row) {
            if ($slow && $i > 0) {
                // Между сообщениями личного аккаунта — пауза, как у человека, а не очередь подряд.
                sleep(random_int(8, 20));
            }
            $contact = $row->contact_id ? DB::table('broadcast_contacts')->where('id', $row->contact_id)->first() : null;
            if (strpos($row->target, 'tg:') === 0) {
                // Ещё не писал: ищем по @имени или номеру прямо перед отправкой.
                try {
                    $person = $driver->findPerson(substr($row->target, 3));
                } catch (\RuntimeException $e) {
                    if (self::mustStop($b, $driver, array_slice($rows, $i))) {
                        return;
                    }
                    self::mark($row->id, 'failed', mb_substr($e->getMessage(), 0, 300));
                    continue;
                }
                $customer = Intake::customerFor($driver::code(), $person['external_id'],
                    $person['name'] ?: (string) ($contact->name ?? ''));
                if (!$customer) {
                    self::mark($row->id, 'failed', 'не удалось завести карточку клиента');
                    continue;
                }
                Intake::rememberContact((int) $account->mailbox_id, $customer, $person['external_id'],
                    ['name' => $person['name'], 'username' => $person['username'] ?? '']);
                $customerId = (int) $customer->id;
                $known = DB::table('channel_contacts')->where('account_id', $account->id)->where('customer_id', $customerId)->first();
                if ($known && $known->blocked_at) {
                    self::mark($row->id, 'skipped', 'заблокировал аккаунт');
                    continue;
                }
            } else {
                $customerId = (int) str_replace('customer:', '', $row->target);
                $customer = Customer::find($customerId);
            }
            if (!$customer) {
                self::mark($row->id, 'failed', 'клиент удалён');
                continue;
            }
            if (Contacts::isOptedOut('telegram', (string) $customerId)) {
                self::mark($row->id, 'skipped', 'отписался (/stop)');
                continue;
            }
            try {
                $text = Placeholders::apply((string) $b->telegram_body, Placeholders::forContact($contact, $account), false);
                if ($b->telegram_stop_hint) {
                    $text .= "\n\n— Чтобы не получать рассылки, отправьте /stop";
                }
                $text = trim($text);
                [$conversation, $thread] = Intake::outgoing($driver::code(), (int) $account->mailbox_id, $customer,
                    $text !== '' ? nl2br(e($text)) : e('Картинка'), (int) $b->created_by, 'Рассылка: '.$b->name,
                    $image ? [$image] : []);
                $result = Outgoing::deliver($driver, $conversation, $thread);
                if (!empty($result['sent'])) {
                    self::mark($row->id, 'sent', null, (int) $conversation->id);
                } else {
                    if (self::mustStop($b, $driver, array_slice($rows, $i))) {
                        return;
                    }
                    $error = (string) ($result['error'] ?? '') ?: 'не доставлено';
                    $code = method_exists($driver, 'lastErrorCode') ? (string) $driver->lastErrorCode() : '';
                    if (in_array($code, ['blocked', 'deactivated'], true)
                        || stripos($error, 'blocked') !== false || stripos($error, 'deactivated') !== false) {
                        DB::table('channel_contacts')->where('account_id', $account->id)->where('customer_id', $customerId)
                            ->update(['blocked_at' => now(), 'updated_at' => now()]);
                        $error = $slow ? 'человек заблокировал аккаунт' : 'человек заблокировал бота';
                    }
                    self::mark($row->id, 'failed', $error, (int) $conversation->id);
                }
            } catch (\Throwable $e) {
                self::mark($row->id, 'failed', mb_substr($e->getMessage(), 0, 300));
                \Log::error('[broadcasts] Telegram '.$row->target.': '.$e->getMessage());
            }
        }
    }

    /** Текст письма для получателя: подстановки по формату письма (простой текст или HTML). */
    public static function emailBody($b, array $vars): string
    {
        $body = (string) $b->email_body;

        return ($b->email_format ?? EmailContent::FORMAT_TEXT) === EmailContent::FORMAT_TEXT
            ? Placeholders::apply($body, $vars, false)
            : Placeholders::applyHtml($body, $vars);
    }

    /** Подключение умеет писать первым (личный аккаунт), а не только отвечать (бот). */
    public static function startsChats($account): bool
    {
        $class = ChannelRegistry::classes()[$account->driver] ?? null;

        return $class && in_array(StartsChats::class, class_implements($class) ?: [], true);
    }

    /**
     * Telegram велел остановиться (слишком много сообщений, вход завершён): текущая и
     * оставшиеся строки порции возвращаются в очередь, рассылка — на паузу с причиной.
     * «Продолжить» потом отправит их, ничего не задвоив.
     */
    private static function mustStop($b, $driver, array $rest): bool
    {
        $code = method_exists($driver, 'lastErrorCode') ? (string) $driver->lastErrorCode() : '';
        if (!in_array($code, self::STOP_CODES, true)) {
            return false;
        }
        DB::table('broadcast_deliveries')->whereIn('id', array_column($rest, 'id'))->where('status', 'sending')
            ->update(['status' => 'pending', 'error' => null, 'claimed_at' => null, 'updated_at' => now()]);
        $reason = $code === 'session_expired'
            ? 'Вход в аккаунт Telegram завершён — подключите аккаунт заново и нажмите «Продолжить».'
            : 'Telegram временно ограничил отправку с этого аккаунта ('.mb_substr((string) $driver->lastError(), 0, 200)
                .'). Чтобы аккаунт не заблокировали, рассылка остановлена. Продолжите через несколько часов.';
        DB::table('broadcasts')->where('id', $b->id)->update(['status' => 'paused', 'pause_reason' => $reason, 'updated_at' => now()]);
        \Log::warning('[broadcasts] рассылка '.$b->id.' остановлена: '.$code);

        return true;
    }

    /** Картинка рассылки для Telegram: ['name', 'mime', 'content'] или null. */
    public static function image($b): ?array
    {
        $path = (string) ($b->telegram_image ?? '');
        if ($path === '') {
            return null;
        }
        $full = storage_path('app/'.$path);
        if (!is_file($full)) {
            \Log::error('[broadcasts] нет файла картинки рассылки '.$b->id.': '.$path);

            return null;
        }

        return [
            'name'    => (string) ($b->telegram_image_name ?: basename($full)),
            'mime'    => (string) ($b->telegram_image_mime ?: 'image/jpeg'),
            'content' => (string) file_get_contents($full),
        ];
    }

    private static function finishIfDone($b): void
    {
        $left = DB::table('broadcast_deliveries')->where('broadcast_id', $b->id)
            ->whereIn('status', ['pending', 'sending'])->count();
        if (!$left) {
            DB::table('broadcasts')->where('id', $b->id)->where('status', 'running')
                ->update(['status' => 'done', 'finished_at' => now(), 'updated_at' => now()]);
        }
    }

    private static function mark(int $id, string $status, ?string $error = null, ?int $conversationId = null): void
    {
        DB::table('broadcast_deliveries')->where('id', $id)->update(array_filter([
            'status'          => $status,
            'error'           => $error,
            'conversation_id' => $conversationId,
            'sent_at'         => $status === 'sent' ? now() : null,
            'updated_at'      => now(),
        ], function ($v, $k) {
            return $v !== null || in_array($k, ['error'], true);
        }, ARRAY_FILTER_USE_BOTH));
    }

    private static function fail(array $ids, string $error): void
    {
        DB::table('broadcast_deliveries')->whereIn('id', $ids)
            ->update(['status' => 'failed', 'error' => $error, 'updated_at' => now()]);
    }

    /** Счётчики для страницы рассылки. */
    public static function progress(int $broadcastId): array
    {
        $rows = DB::table('broadcast_deliveries')->where('broadcast_id', $broadcastId)
            ->groupBy('channel', 'status')->selectRaw('channel, status, COUNT(*) as n')->get();
        $out = [];
        foreach (['email', 'telegram'] as $ch) {
            $out[$ch] = ['pending' => 0, 'sending' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0];
        }
        foreach ($rows as $r) {
            $out[$r->channel][$r->status] = (int) $r->n;
        }

        return $out;
    }
}
