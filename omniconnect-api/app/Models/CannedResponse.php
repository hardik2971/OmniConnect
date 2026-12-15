<?php

namespace App\Models;

/** A saved reply. With auto_reply on, a customer message matching its keywords is answered with it. */
class CannedResponse extends TenantModel
{
    protected $attributes = ['match_type' => 'contains', 'auto_reply' => false, 'is_active' => true, 'usage_count' => 0];

    protected function casts(): array
    {
        return [
            'trigger_keywords' => 'array', 'auto_reply' => 'boolean', 'is_active' => 'boolean',
            'usage_count' => 'integer', 'last_used_at' => 'datetime',
        ];
    }
}
