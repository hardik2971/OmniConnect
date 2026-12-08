<?php

namespace App\Listeners\Connectors;

use App\Events\Domain\InboundMessageReceived;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\Connectors\ConnectorWebhookDispatcher;
use App\Services\Connectors\ConnectorWebhookEvents as E;
use App\Support\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;

/** Inbound message → message_received (+ new_contact_message, message_replied, cta_button_clicked). */
class DispatchInboundMessageWebhooks implements ShouldQueue
{
    public function __construct(private ConnectorWebhookDispatcher $dispatcher) {}

    public function handle(InboundMessageReceived $event): void
    {
        $message = $event->message;
        $businessId = $message->business_id;

        Tenant::run($businessId, function () use ($message, $businessId) {
            $conversation = Conversation::query()->find($message->conversation_id);
            $contact = $conversation ? Contact::query()->find($conversation->contact_id) : null;
            $isNew = Message::query()->where('conversation_id', $message->conversation_id)
                ->where('direction', 'inbound')->count() <= 1;
            $base = [
                'conversation_id' => $message->conversation_id,
                'message_id' => $message->id,
                'contact_id' => $contact?->id,
                'contact_phone' => $contact?->wa_id,
            ];
            $now = now()->toIso8601String();
            $send = fn (string $type, array $data) => $this->dispatcher->dispatch($businessId, $type,
                ['event' => $type, 'timestamp' => $now, 'data' => $data]);

            $send(E::MESSAGE_RECEIVED, $base + [
                'message_type' => $message->type,
                'message_text' => $message->text,
                'is_new_contact_message' => $isNew,
            ]);
            if ($isNew) {
                $send(E::NEW_CONTACT_MESSAGE, $base);
            }
            if ($message->reply_to_wamid) {
                $send(E::MESSAGE_REPLIED, $base + [
                    'replied_to_meta_message_id' => $message->reply_to_wamid,
                    'reply_text' => $message->text,
                ]);
            }
            $payload = (array) ($message->payload ?? []);
            $buttonReply = $payload['button_reply'] ?? $payload['interactive']['button_reply'] ?? null;
            if ($message->type === 'button' || $buttonReply) {
                $send(E::CTA_BUTTON_CLICKED, $base + [
                    'button_id' => $buttonReply['id'] ?? null,
                    'button_text' => $buttonReply['title'] ?? $payload['button']['text'] ?? $payload['text'] ?? $message->text,
                    'button_payload' => $payload['button']['payload'] ?? $payload['payload'] ?? null,
                ]);
            }
        });
    }
}
