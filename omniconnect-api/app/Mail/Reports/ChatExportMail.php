<?php

namespace App\Mail\Reports;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Backup export ready — the encrypted ZIP is attached (reference chat-export-mail.html). */
class ChatExportMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public string $fileName, public string $path, public string $exportedAt, public string $businessCode = '') {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your WhatsApp Chat Backup is Ready – '.$this->fileName);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.reports.chat-export', with: [
            'fileName' => $this->fileName, 'exportedAt' => $this->exportedAt, 'businessCode' => $this->businessCode,
        ]);
    }

    public function attachments(): array
    {
        return is_file($this->path) ? [Attachment::fromPath($this->path)->as($this->fileName)->withMime('application/zip')] : [];
    }
}
