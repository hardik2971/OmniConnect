<?php

namespace App\Models;

class Group extends TenantModel
{
    protected function casts(): array
    {
        return [
            'last_message_at' => 'datetime',
        ];
    }

    public function participants(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(GroupParticipant::class);
    }
}
