<?php

namespace App\Listeners\Connectors;

use App\Events\Domain\MessageStatusUpdated;
use App\Models\Conversation;
use App\Services\Connectors\ConnectorWebhookDispatcher;
use App\Services\Connectors\ConnectorWebhookEvents as E;
use App\Support\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;

/** Outbound status change → *_message_sent / message_delivered / message_read / *_message_failed. */
class DispatchMessageStatusWebhooks implements ShouldQueue
{
    public function __construct(private ConnectorWebhookDispatcher $dispatcher) {}

    public function handle(MessageStatusUpdated $event): void
    {
        $message = $event->message;
        if ($message->direction !== 'outbound') {
            return;
        }
        $isTemplate = $message->type === 'template' || $message->template_id;
        $type = match (strtolower($event->status)) {
            'sent' => $isTemplate ? E::TEMPLATE_MESSAGE_SENT : E::SESSION_MESSAGE_SENT,
            'delivered' => E::MESSAGE_DELIVERED,
            'read' => E::MESSAGE_READ,
            'failed' => $isTemplate ? E::TEMPLATE_MESSAGE_FAILED : E::SESSION_MESSAGE_FAILED,
            default => null,
        };
        if (! $type) {
            return;
        }

        Tenant::run($message->business_id, function () use ($message, $event, $type) {
            $conversation = Conversation::query()->find($message->conversation_id);
            $data = [
                'conversation_id' => $message->conversation_id,
                'message_id' => $message->id,
                'meta_message_id' => $message->wamid,
                'contact_id' => $conversation?->contact_id,
                'message_type' => $message->type,
                'status' => $event->status,
                'sent_by' => $message->sender_id,
            ];
            if ($message->template_id && $message->relationLoaded('template') === false) {
                $template = $message->template()->first();
                if ($template) {
                    $data['template'] = ['name' => $template->name, 'language' => $template->language];
                }
            }
            if ($message->error_code) {
                $data['error'] = ['code' => $message->error_code, 'message' => $message->error_message];
            }
            $this->dispatcher->dispatch($message->business_id, $type,
                ['event' => $type, 'timestamp' => now()->toIso8601String(), 'data' => $data]);
        });
    }
}
