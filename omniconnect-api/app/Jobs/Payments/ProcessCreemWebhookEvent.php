<?php

namespace App\Jobs\Payments;

use App\Models\CreemWebhookEvent;
use App\Services\Payments\CreemWebhookService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Processes one stored (verified) merchant Creem webhook row. Idempotent. */
class ProcessCreemWebhookEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(public string $eventRowId) {}

    public function handle(CreemWebhookService $webhooks): void
    {
        $row = CreemWebhookEvent::find($this->eventRowId);
        if ($row && $row->status === 'received') {
            $webhooks->process($row);
        }
    }
}
