<?php

namespace Modules\Broadcasts\Services;

use Illuminate\Support\Facades\DB;
use Modules\Channels\Services\ChannelRegistry;

/**
 * Получатели рассылок: разбор вставленного списка, добавление из переписки, связь
 * с Telegram и отписки.
 *
 * Главное ограничение Telegram: бот не может написать первым тому, кто ему ни разу
 * не писал. Поэтому получатель в Telegram — это клиент системы, который уже писал
 * выбранному боту (channel_contacts). Тех, кто не писал, можно пригласить личной
 * ссылкой на бота: человек нажимает «Запустить» — и становится доступен.
 */
class Contacts
{
    /**
     * Разбор вставленного текста или CSV: по человеку на строку, поля через «;», «,» или табуляцию.
     * В строке узнаём адрес почты, «@имя» или ссылку t.me/имя в Telegram, остальное — имя.
     *
     * @return array [[name, email, tg_username], ...], число непонятых строк
     */
    public static function parse(string $text): array
    {
        $rows = [];
        $bad = 0;
        foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $email = '';
            $tg = '';
            $nameParts = [];
            foreach (preg_split('/[;,\t]+/', $line) as $field) {
                $field = trim($field, " \"'");
                if ($field === '') {
                    continue;
                }
                if ($email === '' && filter_var($field, FILTER_VALIDATE_EMAIL)) {
                    $email = mb_strtolower($field);
                } elseif ($tg === '' && preg_match('~^(?:@|(?:https?://)?t(?:elegram)?\.me/)([A-Za-z0-9_]{5,32})/?$~i', $field, $m)) {
                    $tg = mb_strtolower($m[1]);
                } else {
                    $nameParts[] = $field;
                }
            }
            if ($email === '' && $tg === '') {
                $bad++;   // заголовок таблицы или строка без адреса — писать некуда
                continue;
            }
            $rows[] = [
                'name'        => mb_substr(trim(implode(' ', $nameParts)), 0, 191),
                'email'       => $email,
                'tg_username' => $tg,
            ];
        }

        return [$rows, $bad];
    }

    /**
     * Добавить в список. Повторы (тот же адрес или @имя, тот же клиент) не добавляются.
     *
     * @return int сколько добавлено
     */
    public static function add(int $listId, array $rows): int
    {
        $existing = DB::table('broadcast_contacts')->where('list_id', $listId)->get();
        $emails = $existing->pluck('email')->filter()->map(function ($e) {
            return mb_strtolower($e);
        })->flip()->all();
        $usernames = $existing->pluck('tg_username')->filter()->flip()->all();
        $customers = $existing->pluck('customer_id')->filter()->flip()->all();

        $added = 0;
        foreach ($rows as $r) {
            $email = mb_strtolower(trim((string) ($r['email'] ?? '')));
            $tg = mb_strtolower(ltrim(trim((string) ($r['tg_username'] ?? '')), '@'));
            $customerId = (int) ($r['customer_id'] ?? 0) ?: null;
            if (($email !== '' && isset($emails[$email])) || ($tg !== '' && isset($usernames[$tg]))
                || ($customerId && isset($customers[$customerId]))) {
                continue;
            }
            if (!$customerId && $tg !== '') {
                $customerId = self::customerByUsername($tg);
            }
            DB::table('broadcast_contacts')->insert([
                'list_id'     => $listId,
                'name'        => mb_substr(trim((string) ($r['name'] ?? '')), 0, 191) ?: null,
                'email'       => $email !== '' ? $email : null,
                'tg_username' => $tg !== '' ? $tg : null,
                'customer_id' => $customerId,
                'token'       => self::token(),
                'created_at'  => now(),
                'updated_at'  => now(),
            ]);
            $added++;
            if ($email !== '') {
                $emails[$email] = true;
            }
            if ($tg !== '') {
                $usernames[$tg] = true;
            }
            if ($customerId) {
                $customers[$customerId] = true;
            }
        }
        DB::table('broadcast_lists')->where('id', $listId)->update(['updated_at' => now()]);

        return $added;
    }

    /** Все, кто писал боту (кроме заблокировавших его), — им бот может писать первым. */
    public static function fromAccount(int $accountId): array
    {
        return DB::table('channel_contacts')
            ->where('account_id', $accountId)
            ->whereNull('blocked_at')
            ->get()
            ->map(function ($c) {
                return ['name' => (string) $c->name, 'email' => '', 'tg_username' => (string) $c->username,
                        'customer_id' => (int) $c->customer_id];
            })->all();
    }

    /** Все, кто писал в почтовый ящик: адрес и имя клиента из переписки. */
    public static function fromMailbox(int $mailboxId): array
    {
        return DB::table('conversations as c')
            ->leftJoin('customers as cu', 'cu.id', '=', 'c.customer_id')
            ->where('c.mailbox_id', $mailboxId)
            ->where('c.state', \App\Conversation::STATE_PUBLISHED)
            ->where('c.customer_email', '<>', '')
            ->whereNotNull('c.customer_email')
            ->groupBy('c.customer_email', 'cu.first_name', 'cu.last_name')
            ->selectRaw("c.customer_email as email, TRIM(CONCAT_WS(' ', cu.first_name, cu.last_name)) as name")
            ->get()
            ->filter(function ($r) {
                return filter_var($r->email, FILTER_VALIDATE_EMAIL);
            })
            ->map(function ($r) {
                return ['name' => (string) $r->name, 'email' => mb_strtolower($r->email), 'tg_username' => ''];
            })->values()->all();
    }

    /** Клиент, который писал какому-нибудь боту под этим @именем. */
    public static function customerByUsername(string $username): ?int
    {
        $id = DB::table('channel_contacts')->where('username', mb_strtolower(ltrim($username, '@')))
            ->orderBy('last_message_at', 'desc')->value('customer_id');

        return $id ? (int) $id : null;
    }

    /**
     * Человек написал боту — привязать к нему получателей, вписанных по @имени,
     * и того, кто пришёл по личной ссылке-приглашению (/start c<token>).
     */
    public static function onMessage($conversation, array $message, $account): void
    {
        $customerId = (int) ($conversation->customer_id ?? 0);
        if (!$customerId) {
            return;
        }
        $text = trim((string) ($message['text'] ?? ''));
        $username = mb_strtolower(ltrim(trim((string) ($message['username'] ?? '')), '@'));

        if ($username !== '') {
            DB::table('broadcast_contacts')->whereNull('customer_id')->where('tg_username', $username)
                ->update(['customer_id' => $customerId, 'updated_at' => now()]);
        }

        if (preg_match('~^/start(?:@\w+)?(?:\s+c([a-f0-9]{24}))?\s*$~i', $text, $m)) {
            // «Запустить» — человек снова хочет получать сообщения бота.
            self::optIn('telegram', (string) $customerId);
            if (!empty($m[1])) {
                $contact = DB::table('broadcast_contacts')->where('token', strtolower($m[1]))->first();
                if ($contact) {
                    DB::table('broadcast_contacts')->where('id', $contact->id)->update([
                        'customer_id' => $customerId,
                        'tg_username' => $contact->tg_username ?: ($username !== '' ? $username : null),
                        'updated_at'  => now(),
                    ]);
                }
            }
        } elseif (preg_match('~^/stop(?:@\w+)?\s*$~i', $text)) {
            self::optOut('telegram', (string) $customerId);
            self::confirmStop($conversation, $account);
        }
    }

    /** Ответить на /stop, чтобы человек видел: просьба услышана. */
    private static function confirmStop($conversation, $account): void
    {
        $driver = $account ? ChannelRegistry::driverFor($account) : null;
        $customer = $conversation->customer;
        if (!$driver || !$customer) {
            return;
        }
        [$conv, $thread] = \Modules\Channels\Services\Intake::outgoing($driver::code(), (int) $account->mailbox_id,
            $customer, e('Готово: рассылки больше не придут. Чтобы снова их получать, отправьте /start'), 0);
        \Modules\Channels\Services\Outgoing::deliver($driver, $conv, $thread);
    }

    public static function isOptedOut(string $kind, string $value): bool
    {
        return DB::table('broadcast_optouts')->where('kind', $kind)->where('value', mb_strtolower($value))->exists();
    }

    public static function optOut(string $kind, string $value): void
    {
        $value = mb_strtolower($value);
        if (!self::isOptedOut($kind, $value)) {
            DB::table('broadcast_optouts')->insert(['kind' => $kind, 'value' => $value, 'created_at' => now()]);
        }
    }

    public static function optIn(string $kind, string $value): void
    {
        DB::table('broadcast_optouts')->where('kind', $kind)->where('value', mb_strtolower($value))->delete();
    }

    /** Личная ссылка на бота: по ней человек «запускает» бота, и тот может ему писать. */
    public static function inviteLink($contact, $account): string
    {
        $username = $account ? (string) $account->setting('username', '') : '';
        if ($username === '' || !$contact) {
            return '';
        }

        return 'https://t.me/'.$username.'?start=c'.$contact->token;
    }

    private static function token(): string
    {
        return bin2hex(random_bytes(12));
    }
}
