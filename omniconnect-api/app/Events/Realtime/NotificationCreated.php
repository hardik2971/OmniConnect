<?php

namespace App\Events\Realtime;

use Illuminate\Broadcasting\PrivateChannel;

/**
 * In-app notification for one user (user_id) or all members (user_id null). One member's notification goes whole on their
 * own channel `private-user.{id}`; one for everyone goes on the tenant channel with ids only (it reaches teammates limited
 * to other channels), and the app refetches the list.
 */
class NotificationCreated extends BusinessBroadcast
{
    public function broadcastAs(): string
    {
        return 'notification.created';
    }

    public function broadcastOn(): array
    {
        $userId = $this->payload['user_id'] ?? null;

        return $userId ? [new PrivateChannel('user.'.$userId)] : parent::broadcastOn();
    }

    public function broadcastWith(): array
    {
        // A user channel spans workspaces: business_id lets the app keep only the open one's.
        return ($this->payload['user_id'] ?? null) ? ['business_id' => $this->businessId] + $this->payload : ['id' => $this->payload['id'] ?? null, 'user_id' => null];
    }
}
