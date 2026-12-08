<?php

namespace App\Mail\Shopify;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Shopify customers/data_request export, emailed to the store owner with the JSON attached. */
class ShopifyDataRequestMail extends Mailable
{
    use Queueable;

    public function __construct(
        public string $shopDomain,
        public string $dataRequestId,
        public string $fileName,
        public string $exportJson,
        public int $recordCount,
        public ?string $businessCode = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Customer data request for '.$this->shopDomain.' – '.config('app.name'));
    }

    public function content(): Content
    {
        return new Content(view: 'emails.shopify.data-request', with: [
            'appName' => config('app.name'),
            'appUrl' => config('services.frontend_url') ?: config('app.url'),
            'websiteUrl' => config('services.website_url') ?: config('app.url'),
            'supportEmail' => config('mail.from.address'),
        ]);
    }

    public function attachments(): array
    {
        return [Attachment::fromData(fn () => $this->exportJson, $this->fileName)->withMime('application/json')];
    }
}
