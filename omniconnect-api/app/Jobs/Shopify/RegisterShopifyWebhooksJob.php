<?php

namespace App\Jobs\Shopify;

use App\Models\ShopifyConnection;
use App\Services\Shopify\ShopifyService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Registers the store's webhook subscriptions after OAuth (kept off the merchant's redirect). */
class RegisterShopifyWebhooksJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public string $connectionId) {}

    public function handle(ShopifyService $shopify): void
    {
        $conn = ShopifyConnection::withoutGlobalScope('business')->find($this->connectionId);
        if ($conn) {
            $shopify->registerWebhooks($conn);
        }
    }
}
