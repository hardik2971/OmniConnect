<?php

namespace App\Events\Realtime;

/** In-app notification for one user (user_id) or all members (user_id null). */
class NotificationCreated extends BusinessBroadcast
{
    public function broadcastAs(): string
    {
        return 'notification.created';
    }
}
