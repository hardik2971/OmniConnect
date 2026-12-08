<?php

namespace App\Models;

class PushSubscription extends TenantModel
{
    protected $hidden = ['p256dh', 'auth', 'token'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'last_used_at' => 'datetime',
        ];
    }
}
