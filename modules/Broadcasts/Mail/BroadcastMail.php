<?php

namespace Modules\Broadcasts\Mail;

use Illuminate\Mail\Mailable;
use Modules\Broadcasts\Services\Placeholders;

/**
 * Письмо рассылки — каждому отдельно, не копией: адреса получателей друг другу не видны.
 *
 * Заголовки List-Unsubscribe дают почтовым программам кнопку «Отписаться» рядом
 * с отправителем, а Gmail и Mail.ru без них чаще отправляют рассылки в спам.
 */
class BroadcastMail extends Mailable
{
    public $mailbox;
    public $mailSubject;
    public $text;
    public $unsubscribeUrl;

    public function __construct($mailbox, string $subject, string $text, string $unsubscribeUrl)
    {
        $this->mailbox = $mailbox;
        $this->mailSubject = $subject;
        $this->text = $text;
        $this->unsubscribeUrl = $unsubscribeUrl;
    }

    public function build()
    {
        \MailHelper::prepareMailable($this);

        $unsubscribe = $this->unsubscribeUrl;
        $this->withSwiftMessage(function ($message) use ($unsubscribe) {
            $headers = $message->getHeaders();
            $headers->addTextHeader('X-FreeScout-Mail-Type', 'broadcast');
            $headers->addTextHeader('Precedence', 'bulk');
            if ($unsubscribe !== '') {
                $headers->addTextHeader('List-Unsubscribe', '<'.$unsubscribe.'>');
                $headers->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
            }

            return $message;
        });

        $from = method_exists($this->mailbox, 'getMailFrom') ? $this->mailbox->getMailFrom() : [];
        $plain = $this->text.($unsubscribe !== '' ? "\n\n—\nОтписаться от рассылки: ".$unsubscribe : '');

        return $this->from($this->mailbox->email, (string) ($from['name'] ?? $this->mailbox->name))
            ->replyTo($this->mailbox->email, (string) ($from['name'] ?? $this->mailbox->name))
            ->subject($this->mailSubject)
            ->view('broadcasts::emails.broadcast', [
                'body'        => Placeholders::textToHtml($this->text),
                'unsubscribe' => $unsubscribe,
                'sender'      => (string) ($from['name'] ?? $this->mailbox->name),
            ])
            ->text('broadcasts::emails.broadcast_text', ['plain' => $plain]);
    }
}
