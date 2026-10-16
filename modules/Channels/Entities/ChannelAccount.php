<?php

namespace Modules\Channels\Entities;

use Illuminate\Database\Eloquent\Model;

/**
 * Подключение канала — один бот, один номер, одна форма на сайте.
 *
 * У каждого подключения свой служебный ящик: в нём живут его диалоги, по нему ответ
 * находит, через кого уходить, и через права на него решается, кто этого бота видит.
 *
 * Секреты (токен, секрет вебхука) лежат зашифрованным JSON: токен мессенджера — это
 * полный доступ к переписке компании.
 */
class ChannelAccount extends Model
{
    protected $table = 'channel_accounts';

    protected $casts = ['active' => 'boolean'];

    /** Расшифрованные секреты на время запроса — чтобы не расшифровывать на каждый вызов. */
    private $plainSecrets = null;

    public function mailbox()
    {
        return $this->belongsTo(\App\Mailbox::class, 'mailbox_id');
    }

    public function setting(string $name, $default = null)
    {
        $all = json_decode((string) $this->settings, true);

        return is_array($all) && array_key_exists($name, $all) ? $all[$name] : $default;
    }

    public function setSetting(string $name, $value): void
    {
        $all = json_decode((string) $this->settings, true);
        $all = is_array($all) ? $all : [];
        $all[$name] = $value;
        $this->settings = json_encode($all, JSON_UNESCAPED_UNICODE);
    }

    public function secret(string $name): string
    {
        if ($this->plainSecrets === null) {
            $this->plainSecrets = [];
            if ((string) $this->secrets !== '') {
                try {
                    $decoded = json_decode((string) \Helper::decrypt($this->secrets), true);
                    $this->plainSecrets = is_array($decoded) ? $decoded : [];
                } catch (\Throwable $e) {
                    // Чаще всего это смена ключа приложения: старое значение уже не расшифровать.
                    \Log::error('[channels] секреты подключения '.$this->id.' не расшифровать: '.$e->getMessage());
                }
            }
        }

        return (string) ($this->plainSecrets[$name] ?? '');
    }

    public function setSecret(string $name, string $value): void
    {
        $this->secret($name);   // загрузить остальные, чтобы не затереть
        $this->plainSecrets[$name] = $value;
        $this->secrets = \Helper::encrypt(json_encode($this->plainSecrets));
    }

    /**
     * Секрет для вебхука: мессенджер присылает его с каждым запросом. Заводится сам —
     * подключение, у которого вебхук открыт всему интернету, это чужие сообщения в переписке.
     */
    public function webhookSecret(): string
    {
        $secret = $this->secret('webhook_secret');
        if ($secret === '') {
            $secret = bin2hex(random_bytes(16));
            $this->setSecret('webhook_secret', $secret);
            if ($this->exists) {
                $this->save();
            }
        }

        return $secret;
    }

    /** Адрес, на который мессенджер шлёт сообщения этого подключения. */
    public function webhookUrl(): string
    {
        return rtrim((string) config('app.url'), '/').'/channels/webhook/'.$this->driver.'/'.$this->id;
    }
}
