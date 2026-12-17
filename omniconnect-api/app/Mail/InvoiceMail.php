<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** A subscription invoice: the printable invoice is the body, and is attached so it can be kept or printed. */
class InvoiceMail extends Mailable
{
    use Queueable;

    public function __construct(public string $invoiceNumber, public string $invoiceHtml) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: config('app.name').' — Invoice '.$this->invoiceNumber);
    }

    public function content(): Content
    {
        return new Content(htmlString: $this->invoiceHtml);
    }

    public function attachments(): array
    {
        return [Attachment::fromData(fn () => $this->invoiceHtml, $this->invoiceNumber.'.html')->withMime('text/html')];
    }
}
