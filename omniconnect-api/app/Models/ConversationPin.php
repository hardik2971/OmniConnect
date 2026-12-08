<?php

namespace App\Models;

class ConversationPin extends TenantModel
{
    protected function casts(): array
    {
        return [
            'pinned_at' => 'datetime',
        ];
    }
}
