<?php

namespace App\Models;

class ConversationTeam extends TenantModel
{
    public function team(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Team::class);
    }
}
