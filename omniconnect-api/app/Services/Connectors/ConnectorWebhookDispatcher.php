<?php

namespace App\Services\Connectors;

use App\Jobs\Connectors\DeliverConnectorWebhook;
use App\Models\ConnectorWebhook;
use App\Models\ConnectorWebhookLog;
use Illuminate\Support\Facades\Log;

/**
 * Fans an event out to every ENABLED outgoing webhook of the business subscribed to it.
 * A "pending" log row (status_code null) is written per webhook BEFORE the queued delivery
 * so a delivery that hangs still leaves a trace. Never throws.
 */
class ConnectorWebhookDispatcher
{
    /**
     * @param  array  $payload  the full body to POST, conventionally { event, timestamp, data }.
     *                          When it has no `event` key it is wrapped as { event, timestamp, data: $payload }.
     */
    public function dispatch(string $businessId, string $event, array $payload): void
    {
        try {
            if (! array_key_exists('event', $payload)) {
                $payload = ['event' => $event, 'timestamp' => now()->toIso8601String(), 'data' => $payload];
            }

            $hooks = ConnectorWebhook::withoutGlobalScope('business')
                ->where('business_id', $businessId)->where('status', 'enabled')->get()
                ->filter(fn (ConnectorWebhook $h) => in_array($event, (array) $h->event_types, true));

            foreach ($hooks as $hook) {
                $log = new ConnectorWebhookLog([
                    'connector_webhook_id' => $hook->id,
                    'created_by' => $hook->created_by,
                    'url' => $hook->url,
                    'event_type' => $event,
                    'retries_count' => 0,
                    'request_payload' => $payload,
                    'last_attempt_at' => now(),
                ]);
                $log->business_id = $businessId;
                $log->save();

                DeliverConnectorWebhook::dispatch($businessId, $hook->id, $log->id);
            }
        } catch (\Throwable $e) {
            Log::error('[connector-webhook] dispatch failed', ['business_id' => $businessId, 'event' => $event, 'error' => $e->getMessage()]);
        }
    }
}
