<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Team invitation / admin notices (inline HTML so no extra view files are needed). */
class InvitationMail extends Mailable
{
    use Queueable;

    public function __construct(
        public string $subjectLine,
        public string $heading,
        public string $bodyText,
        public ?string $actionUrl = null,
        public ?string $actionLabel = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine);
    }

    public function content(): Content
    {
        $e = fn (?string $s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $button = $this->actionUrl
            ? '<p style="margin:28px 0"><a href="'.$e($this->actionUrl).'" style="background:#25d366;color:#fff;padding:12px 22px;border-radius:8px;text-decoration:none;font-weight:600">'.$e($this->actionLabel ?? 'Open').'</a></p>'
              .'<p style="color:#6b7280;font-size:12px">If the button does not work, copy this link:<br>'.$e($this->actionUrl).'</p>'
            : '';

        return new Content(htmlString: '<div style="font-family:Arial,sans-serif;max-width:560px;margin:0 auto;padding:24px;color:#111827">'
            .'<h2 style="margin:0 0 16px">'.$e($this->heading).'</h2>'
            .'<p style="line-height:1.6;white-space:pre-line">'.$e($this->bodyText).'</p>'.$button
            .'<p style="color:#9ca3af;font-size:12px;margin-top:32px">'.$e(config('app.name')).'</p></div>');
    }
}
