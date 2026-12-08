<?php

namespace App\Jobs\Payments;

use App\Models\RazorpayWebhookEvent;
use App\Services\Payments\RazorpayWebhookService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Processes one stored (verified) merchant Razorpay webhook row. Idempotent. */
class ProcessRazorpayWebhookEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(public string $eventRowId) {}

    public function handle(RazorpayWebhookService $webhooks): void
    {
        $row = RazorpayWebhookEvent::find($this->eventRowId);
        if ($row && $row->status === 'received') {
            $webhooks->process($row);
        }
    }
}
