<?php

namespace App\Listeners\Shopify;

use App\Events\Domain\InboundMessageReceived;
use App\Services\Shopify\ShopifyCodService;
use App\Support\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;

/** Applies a customer's COD Confirm/Cancel tap to the Shopify order (tags it + acknowledges). */
class HandleShopifyCodReply implements ShouldQueue
{
    public function handle(InboundMessageReceived $event): void
    {
        $message = $event->message;
        if (! ShopifyCodService::extractPayload($message)) {
            return;
        }
        Tenant::run($message->business_id, fn () => app(ShopifyCodService::class)->handleReply($message));
    }
}
