<?php

namespace Modules\Channels\Contracts;

use Modules\Channels\Entities\ChannelAccount;

/** Готовая привязка драйвера к подключению — чтобы не писать её в каждом драйвере. */
trait HasAccount
{
    /** @var ChannelAccount|null */
    protected $account = null;

    public function setAccount(ChannelAccount $account): void
    {
        $this->account = $account;
    }

    public function account(): ?ChannelAccount
    {
        return $this->account;
    }
}
