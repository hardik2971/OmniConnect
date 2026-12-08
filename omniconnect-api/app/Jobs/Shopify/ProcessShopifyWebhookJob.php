<?php

namespace App\Jobs\Shopify;

use App\Services\Shopify\ShopifyWebhookService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

/** Processes one verified, de-duplicated Shopify webhook after the receiver acked it. */
class ProcessShopifyWebhookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [30, 120];

    public function __construct(
        public string $topic,
        public string $shopDomain,
        public array $payload,
        public ?string $triggeredAt = null,
    ) {}

    public function handle(ShopifyWebhookService $service): void
    {
        $service->process($this->topic, $this->shopDomain, $this->payload, $this->triggeredAt ? Carbon::parse($this->triggeredAt) : null);
    }
}
