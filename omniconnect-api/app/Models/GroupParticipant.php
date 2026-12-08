<?php

namespace App\Models;

class GroupParticipant extends TenantModel
{
    protected function casts(): array
    {
        return [
            'is_admin' => 'boolean',
            'joined_at' => 'datetime',
            'left_at' => 'datetime',
        ];
    }
}
