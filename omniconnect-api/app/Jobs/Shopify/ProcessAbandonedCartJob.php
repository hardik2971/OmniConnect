<?php

namespace App\Jobs\Shopify;

use App\Services\Shopify\ShopifyAbandonedCartService;
use App\Support\Tenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Delayed abandoned-cart recovery (replaces the RabbitMQ delayed exchange). The payload is a
 * pointer only — the service re-reads and re-validates the checkout (still pending? consent?)
 * and claims it atomically, so a converted checkout is never messaged. Never retried.
 */
class ProcessAbandonedCartJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public string $businessId, public string $checkoutId) {}

    public function handle(ShopifyAbandonedCartService $service): void
    {
        Tenant::run($this->businessId, fn () => $service->processJob($this->checkoutId));
    }
}
