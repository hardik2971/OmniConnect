<?php

namespace App\Models;

class NotificationMaterial extends TenantModel
{
    protected function casts(): array
    {
        return [
            'user_ids' => 'array',
        ];
    }

    public function creator(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
