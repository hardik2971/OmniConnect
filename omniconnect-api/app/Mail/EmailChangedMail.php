<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Sent to the old address after somebody changed the sign-in email of the account. */
class EmailChangedMail extends Mailable
{
    use Queueable;

    public function __construct(public string $userName, public string $newEmail) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: config('app.name').' — Your sign-in email was changed');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.email-changed', with: ['masked' => self::mask($this->newEmail)]);
    }

    /** j•••@example.com: enough to recognise, not enough to copy. */
    public static function mask(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($local, 0, 1).'•••@'.$domain;
    }
}
