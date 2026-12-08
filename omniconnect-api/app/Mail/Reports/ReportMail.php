<?php

namespace App\Mail\Reports;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Base for the scheduled analytics report mails: renders an emails.reports.* view with
 * the metric values and attaches an optional CSV (reference: mail.service deliver()).
 */
abstract class ReportMail extends Mailable
{
    use Queueable, SerializesModels;

    /** @param array<string, mixed> $values view variables (businessCode, dateRange, metrics…) */
    public function __construct(public array $values, public ?string $csv = null, public ?string $csvName = null) {}

    abstract protected function viewName(): string;

    abstract protected function subjectLine(): string;

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine());
    }

    public function content(): Content
    {
        return new Content(view: $this->viewName(), with: $this->values);
    }

    public function attachments(): array
    {
        if ($this->csv === null) {
            return [];
        }

        return [Attachment::fromData(fn () => $this->csv, $this->csvName ?? 'report.csv')->withMime('text/csv')];
    }
}
