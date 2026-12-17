<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class OtpMail extends Mailable
{
    use Queueable;

    public function __construct(public string $code, public string $purpose, public int $minutes) {}

    public function envelope(): Envelope
    {
        $subjects = [
            'email_verification' => 'Verify your email',
            'login' => 'Your sign-in code',
            'password_reset' => 'Reset your password',
            'two_factor_login' => 'Your two-step verification code',
            'two_factor_setup' => 'Confirm two-step verification',
            'email_change' => 'Confirm your new sign-in email',
        ];

        return new Envelope(subject: config('app.name').' — '.($subjects[$this->purpose] ?? 'Your verification code'));
    }

    public function content(): Content
    {
        return new Content(view: 'mail.otp');
    }
}
