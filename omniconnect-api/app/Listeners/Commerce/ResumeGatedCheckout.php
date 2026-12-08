<?php

namespace App\Listeners\Commerce;

use App\Events\Domain\MessageStatusUpdated;
use App\Services\Commerce\CatalogCheckoutService;
use Illuminate\Contracts\Queue\ShouldQueue;

/** Once an order_placed confirmation is delivered/read, release that order's gated payment step. */
class ResumeGatedCheckout implements ShouldQueue
{
    public function handle(MessageStatusUpdated $event): void
    {
        if (in_array($event->status, ['delivered', 'read'], true) && $event->message->id) {
            app(CatalogCheckoutService::class)->resumeGated($event->message->id);
        }
    }
}
