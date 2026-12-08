<?php

namespace App\Listeners\Connectors;

use App\Events\Domain\ConversationAssigned;
use App\Services\Connectors\ConnectorWebhookDispatcher;
use App\Services\Connectors\ConnectorWebhookEvents as E;
use Illuminate\Contracts\Queue\ShouldQueue;

class DispatchConversationAssignedWebhook implements ShouldQueue
{
    public function __construct(private ConnectorWebhookDispatcher $dispatcher) {}

    public function handle(ConversationAssigned $event): void
    {
        $c = $event->conversation;
        $this->dispatcher->dispatch($c->business_id, E::CONVERSATION_ASSIGNED, [
            'event' => E::CONVERSATION_ASSIGNED,
            'timestamp' => now()->toIso8601String(),
            'data' => [
                'conversation_id' => $c->id,
                'contact_id' => $c->contact_id,
                'assignee_id' => $c->assignee_id,
                'team_id' => $c->team_id,
                'status' => $c->status,
                'is_bot_active' => (bool) $c->is_bot_active,
            ],
        ]);
    }
}
