<?php

namespace App\Models;

/** A marketing-website browser: visitor id and/or its web-push subscription. */
class LandingPageNotification extends BaseModel
{
    protected $hidden = ['endpoint', 'p256dh', 'auth'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'last_seen_at' => 'datetime',
            'last_sent_at' => 'datetime',
        ];
    }
}
