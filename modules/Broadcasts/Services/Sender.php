<?php

namespace Modules\Broadcasts\Services;

use App\Customer;
use App\Mailbox;
use Illuminate\Support\Facades\DB;
use Modules\Broadcasts\Mail\BroadcastMail;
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
     * Кому и как уйдёт рассылка — без записи в базу (для предпросмотра) или с записью.
     *
     * @return array ['email' => [...], 'telegram' => [...]] — строки с target, name, status, error
     */
    public static function plan($broadcast): array
    {
        $contacts = DB::table('broadcast_contacts')->where('list_id', $broadcast->list_id)->orderBy('id')->get();
        $account = $broadcast->account_id ? ChannelRegistry::account((int) $broadcast->account_id) : null;
        $reachable = $account
            ? DB::table('channel_contacts')->where('account_id', $account->id)->get()->keyBy('customer_id')
            : collect();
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
                $row = ['contact_id' => $c->id, 'name' => $c->name, 'target' => 'customer:'.(int) $c->customer_id, 'status' => 'pending', 'error' => null];
                $known = $c->customer_id ? $reachable->get($c->customer_id) : null;
                if (!$account) {
                    $row['status'] = 'skipped';
                    $row['error'] = 'не выбран бот';
                } elseif (!$c->customer_id || !$known) {
                    $row['status'] = 'skipped';
                    $row['error'] = $c->tg_username || $c->customer_id
                        ? 'не писал этому боту — бот не может написать первым'
                        : 'нет Telegram';
                } elseif ($known->blocked_at) {
                    $row['status'] = 'skipped';
                    $row['error'] = 'заблокировал бота';
                } elseif (isset($tgOut[(string) $c->customer_id])) {
                    $row['status'] = 'skipped';
                    $row['error'] = 'отписался (/stop)';
                }
                if ($row['status'] === 'skipped' && !$c->customer_id) {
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
                'status'      => 'running',
                'started_at'  => $broadcast->started_at ?: now(),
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
                    self::sendTelegram($b, self::TELEGRAM_PER_MINUTE);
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
                    Placeholders::apply((string) $b->email_body, $vars, false), $contact ? Placeholders::unsubscribeUrl($contact) : '');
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
            self::fail(array_column($rows, 'id'), 'бот рассылки отключён или удалён');

            return;
        }
        // Картинку читаем один раз на порцию, а не на каждого получателя.
        $image = self::image($b);
        foreach ($rows as $row) {
            $customerId = (int) str_replace('customer:', '', $row->target);
            $customer = Customer::find($customerId);
            if (!$customer) {
                self::mark($row->id, 'failed', 'клиент удалён');
                continue;
            }
            if (Contacts::isOptedOut('telegram', (string) $customerId)) {
                self::mark($row->id, 'skipped', 'отписался (/stop)');
                continue;
            }
            try {
                $contact = $row->contact_id ? DB::table('broadcast_contacts')->where('id', $row->contact_id)->first() : null;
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
                    $error = (string) ($result['error'] ?? '') ?: 'не доставлено';
                    if (stripos($error, 'blocked') !== false || stripos($error, 'deactivated') !== false) {
                        DB::table('channel_contacts')->where('account_id', $account->id)->where('customer_id', $customerId)
                            ->update(['blocked_at' => now(), 'updated_at' => now()]);
                        $error = 'человек заблокировал бота';
                    }
                    self::mark($row->id, 'failed', $error, (int) $conversation->id);
                }
            } catch (\Throwable $e) {
                self::mark($row->id, 'failed', mb_substr($e->getMessage(), 0, 300));
                \Log::error('[broadcasts] Telegram '.$row->target.': '.$e->getMessage());
            }
        }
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
