<?php

namespace Modules\Broadcasts\Mail;

use Illuminate\Mail\Mailable;
use Modules\Broadcasts\Services\EmailContent;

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
    public $mailBody;
    public $unsubscribeUrl;
    public $format;
    public $mailFiles;

    /**
     * @param string $body   текст после подстановок — в формате $format (см. EmailContent)
     * @param array  $files  вложения: [['path' => от storage/app, 'name', 'mime'], ...]
     */
    public function __construct($mailbox, string $subject, string $body, string $unsubscribeUrl,
                                string $format = EmailContent::FORMAT_TEXT, array $files = [])
    {
        $this->mailbox = $mailbox;
        $this->mailSubject = $subject;
        $this->mailBody = $body;
        $this->unsubscribeUrl = $unsubscribeUrl;
        $this->format = $format;
        $this->mailFiles = $files;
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
        $sender = (string) ($from['name'] ?? $this->mailbox->name);

        $mail = $this->from($this->mailbox->email, $sender)
            ->replyTo($this->mailbox->email, $sender)
            ->subject($this->mailSubject)
            ->view('broadcasts::emails.raw', ['html' => EmailContent::document($this->format, $this->mailBody, $unsubscribe, $sender)])
            ->text('broadcasts::emails.broadcast_text', ['plain' => EmailContent::plain($this->format, $this->mailBody, $unsubscribe)]);

        foreach ($this->mailFiles as $f) {
            $mail->attach(storage_path('app/'.$f['path']), ['as' => (string) $f['name'], 'mime' => (string) ($f['mime'] ?? '')]);
        }

        return $mail;
    }
}
