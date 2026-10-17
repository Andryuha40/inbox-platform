<?php

namespace Modules\Channels\Contracts;

/**
 * Подключение идёт в несколько шагов: после первых полей мессенджер просит ещё что-то.
 *
 * Так входят в личный аккаунт Telegram: номер → код, который Telegram прислал
 * в приложение, → облачный пароль, если он включён. Драйвер бросает это исключение
 * из prepare(): окно «Подключить» показывает сообщение и новые поля, а при следующей
 * отправке prepare() получает и прежние поля, и новые, и значения из keep.
 */
class NeedsInput extends \RuntimeException
{
    /** @var array поля в том же виде, что accountFields() */
    public $fields;

    /** @var array скрытые значения, которые нужно вернуть следующим шагом: ['login' => '…'] */
    public $keep;

    public function __construct(string $message, array $fields, array $keep = [])
    {
        parent::__construct($message);
        $this->fields = $fields;
        $this->keep = $keep;
    }
}
