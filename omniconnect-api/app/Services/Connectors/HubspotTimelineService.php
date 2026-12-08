<?php

namespace App\Services\Connectors;

use App\Models\Conversation;
use App\Models\HubspotContactLink;
use App\Models\Message;
use App\Support\Tenant;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Logs WhatsApp messages to the linked contact's HubSpot activity timeline. No-op unless
 * services.hubspot.timeline_event_type is set, HubSpot is connected and the contact is synced.
 */
class HubspotTimelineService
{
    public function __construct(private HubspotService $oauth) {}

    public function log(Message $message): void
    {
        $eventType = config('services.hubspot.timeline_event_type');
        if (! $eventType) {
            return;
        }
        try {
            Tenant::run($message->business_id, function () use ($message, $eventType) {
                if (! $this->oauth->isConnected($message->business_id)) {
                    return;
                }
                $conversation = Conversation::query()->find($message->conversation_id);
                $link = $conversation ? HubspotContactLink::query()->where('contact_id', $conversation->contact_id)->first() : null;
                if (! $link) {
                    return;
                }
                $text = trim((string) $message->text);
                $body = $text !== '' ? mb_strimwidth($text, 0, 501, '…') : '['.$message->type.']';

                $res = Http::withToken($this->oauth->accessToken($message->business_id))->timeout(15)
                    ->post(HubspotService::TIMELINE_EVENTS_URL, [
                        'eventTypeName' => $eventType,
                        'objectId' => $link->hubspot_contact_id,
                        'id' => $message->id, // idempotent per event type
                        'timestamp' => ($message->created_at ?? now())->toIso8601String(),
                        'properties' => [
                            'direction' => $message->direction === 'inbound' ? 'Received' : 'Sent',
                            'messageType' => $message->type,
                            'body' => $body,
                        ],
                    ]);
                if (! $res->successful()) {
                    Log::warning('[HubSpot timeline] event rejected', ['status' => $res->status(), 'detail' => $res->body()]);
                }
            });
        } catch (\Throwable $e) {
            Log::warning('[HubSpot timeline] log failed', ['message_id' => $message->id, 'error' => $e->getMessage()]);
        }
    }
}
