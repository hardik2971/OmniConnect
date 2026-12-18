<?php

namespace App\Events\Realtime;

use Illuminate\Broadcasting\PrivateChannel;

/**
 * A call row changed (ringing, answered, ended…) or a call-permission reply came in.
 * With $userIds (the members who may open the call's chat) the formatted call (+ sdp when present) goes on each of their
 * own channels `private-user.{id}`. Without, it goes on the tenant channel with ids and status only, since that channel
 * reaches teammates limited to other channels.
 */
class CallUpdated extends BusinessBroadcast
{
    /** @param  list<string>|null  $userIds */
    public function __construct(string $businessId, array $payload, public ?array $userIds = null)
    {
        parent::__construct($businessId, $payload);
    }

    public function broadcastAs(): string
    {
        return 'call.updated';
    }

    public function broadcastOn(): array
    {
        return $this->userIds === null ? parent::broadcastOn()
            : array_map(fn (string $id) => new PrivateChannel('user.'.$id), array_values($this->userIds));
    }

    public function broadcastWith(): array
    {
        if ($this->userIds !== null) {
            // A user channel spans workspaces: business_id lets the app keep only the open one's.
            return ['business_id' => $this->businessId] + $this->payload;
        }

        return array_filter([
            'type' => $this->payload['type'] ?? null,
            'call_id' => $this->payload['call']['id'] ?? null,
            'status' => $this->payload['call']['status'] ?? null,
            'contact_id' => $this->payload['contact_id'] ?? null,
            'response' => $this->payload['response'] ?? null,
        ], fn ($v) => $v !== null);
    }
}
