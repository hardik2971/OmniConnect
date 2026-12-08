<?php

namespace App\Models;

class GroupJoinRequest extends TenantModel
{
    protected function casts(): array
    {
        return [
            'decided_at' => 'datetime',
        ];
    }
}
