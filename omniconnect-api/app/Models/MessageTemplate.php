<?php

namespace App\Models;

class MessageTemplate extends TenantModel
{
    protected function casts(): array
    {
        return [
            'components' => 'array',
            'click_tracking_enabled' => 'boolean',
            'synced_at' => 'datetime',
        ];
    }

    public function isApproved(): bool
    {
        return $this->status === 'APPROVED';
    }
}
