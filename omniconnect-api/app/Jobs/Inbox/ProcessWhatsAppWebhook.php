<?php

namespace App\Jobs\Inbox;

use App\Models\WhatsappWebhookEvent;
use App\Services\WhatsApp\WebhookProcessor;
use App\Support\Tenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/** Processes one stored WhatsApp webhook delivery. Idempotent: already-processed events are skipped. */
class ProcessWhatsAppWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [10, 60];

    public function __construct(public string $eventId) {}

    public function handle(WebhookProcessor $processor): void
    {
        $event = WhatsappWebhookEvent::find($this->eventId);
        if (! $event || $event->status === 'processed') {
            return;
        }
        $event->increment('attempts');

        try {
            $processor->process($event->payload ?? []);
            $event->update(['status' => 'processed', 'processed_at' => now(), 'error' => null]);
        } catch (\Throwable $e) {
            $event->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 2000)]);
            Log::error('WhatsApp webhook processing failed', ['event' => $event->id, 'error' => $e->getMessage()]);
            throw $e;
        } finally {
            Tenant::set(null);
        }
    }
}
