<?php

namespace Modules\Channels\Services;

use App\Mailbox;
use App\User;
use Modules\Channels\Entities\ChannelAccount;

/**
 * Добавление и обслуживание подключений: «Добавить бота», «Отключить», «Подключить снова».
 *
 * У подключения свой служебный ящик — он заводится здесь же. Писем в нём нет: это
 * место, где живут диалоги бота, и рычаг прав — кто видит ящик, тот видит бота.
 */
class Accounts
{
    /**
     * @param array $input   поля формы драйвера (accountFields)
     * @param bool  $forAll  открыть бота всем сотрудникам; иначе — только добавившему
     *                       (администраторы видят всё в любом случае)
     *
     * @throws \RuntimeException с текстом для человека
     */
    public static function create(string $driverKey, array $input, bool $forAll, User $by): ChannelAccount
    {
        $probe = ChannelRegistry::find($driverKey);
        if (!$probe) {
            throw new \RuntimeException('Такой мессенджер не установлен.');
        }

        $account = new ChannelAccount();
        $account->driver = $driverKey;
        $account->active = true;
        $probe->setAccount($account);
        $name = trim($probe->prepare($input));
        $account->name = mb_substr($name !== '' ? $name : $probe::title(), 0, 191);

        // Один и тот же бот дважды — два вебхука на один адрес мессенджера: второй
        // подключённый молча отберёт сообщения у первого.
        $identity = (string) $account->setting('identity', '');
        if ($identity !== '') {
            foreach (ChannelRegistry::accounts() as $other) {
                if ($other->driver === $driverKey && (string) $other->setting('identity', '') === $identity) {
                    throw new \RuntimeException($account->name.' уже подключён.');
                }
            }
        }

        $account->save();
        $mailbox = null;
        $connected = false;
        try {
            // Сначала мессенджер должен принять адрес: если нет — подключения нет вовсе,
            // без полуживых записей в списке.
            $probe->connect();
            $connected = true;

            $mailbox = new Mailbox();
            $mailbox->fill([
                'name'        => mb_substr($account->name, 0, 40),
                'email'       => self::mailboxEmail($driverKey, $account),
                // Без забора почты: сообщения приходят вебхуком. Ядро требует значение,
                // а забирает только ящики с протоколом 1 (IMAP) и 2 (POP3).
                'in_protocol' => 0,
            ]);
            $mailbox->save();

            $userIds = $forAll
                ? User::where('status', User::STATUS_ACTIVE)->pluck('id')->all()
                : [$by->id];
            $mailbox->users()->sync($userIds);
            $mailbox->syncPersonalFolders($userIds);

            $account->mailbox_id = $mailbox->id;
            $account->save();
        } catch (\Throwable $e) {
            // Отключаем, только если сами подключили: иначе снесли бы вебхук, которым бот
            // пользовался до нас (другая система, n8n), хотя мы ничего не поменяли.
            if ($connected) {
                try {
                    $probe->disconnect();
                } catch (\Throwable $ignored) {
                }
            }
            if ($mailbox && $mailbox->exists) {
                self::deleteMailbox($mailbox);
            }
            $account->delete();
            ChannelRegistry::forget();
            \Log::error('[channels] добавление подключения '.$driverKey.': '.$e->getMessage());

            throw new \RuntimeException($e instanceof \RuntimeException
                ? $e->getMessage()
                : 'Не удалось подключить: '.mb_substr($e->getMessage(), 0, 200));
        }

        ChannelRegistry::forget();

        return $account;
    }

    /** Отключить: мессенджер перестаёт слать сообщения, переписка и бот в списке остаются. */
    public static function disable(ChannelAccount $account): void
    {
        $driver = ChannelRegistry::driverFor($account);
        if ($driver) {
            $driver->disconnect();
        }
        $account->active = false;
        $account->save();
        ChannelRegistry::forget();
    }

    /** Подключить снова (или после смены адреса системы). */
    public static function enable(ChannelAccount $account): void
    {
        $driver = ChannelRegistry::driverFor($account);
        if (!$driver) {
            throw new \RuntimeException('Модуль этого мессенджера не установлен.');
        }
        $driver->connect();
        $account->active = true;
        $account->save();
        ChannelRegistry::forget();
    }

    /**
     * Удалить служебный ящик, не задев сотрудников.
     *
     * ОПАСНО: ядро при удалении ящика вызывает $mailbox->users()->delete() — это удаляет
     * не доступы, а самих сотрудников, у которых был доступ к ящику. Поэтому сначала
     * снимаем доступы (detach), и только потом удаляем ящик.
     */
    public static function deleteMailbox(Mailbox $mailbox): void
    {
        $mailbox->users()->detach();
        $mailbox->delete();
    }

    /**
     * Адрес служебного ящика. Почта на него не ходит, но ядру нужен уникальный адрес,
     * не совпадающий с адресом сотрудника.
     */
    private static function mailboxEmail(string $driverKey, ChannelAccount $account): string
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost';
        if (strpos($host, '.') === false) {
            $host .= '.local';
        }
        $slug = strtolower(preg_replace('/[^A-Za-z0-9_]+/', '', (string) $account->name));
        $base = $driverKey.'-'.($slug !== '' ? mb_substr($slug, 0, 40) : $account->id);

        $email = $base.'@'.$host;
        for ($i = 2; Mailbox::where('email', $email)->exists() || Mailbox::userEmailExists($email); $i++) {
            $email = $base.'-'.$i.'@'.$host;
        }

        return $email;
    }
}
