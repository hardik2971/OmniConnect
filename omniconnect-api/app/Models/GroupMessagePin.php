<?php

namespace App\Models;

class GroupMessagePin extends TenantModel
{
    protected function casts(): array
    {
        return [
            'pinned_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function message(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(GroupMessage::class, 'group_message_id');
    }
}
