<?php

namespace App\Models;

class Notification extends TenantModel
{
    protected function casts(): array
    {
        return [
            'data' => 'array',
            'read_at' => 'datetime',
        ];
    }
}
