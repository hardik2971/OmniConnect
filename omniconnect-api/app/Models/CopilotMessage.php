<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

class CopilotMessage extends TenantModel
{
    protected function casts(): array
    {
        return ['data' => 'array', 'position' => 'integer'];
    }

    /** Changes suggested in this answer. */
    public function actions(): HasMany
    {
        return $this->hasMany(CopilotAction::class)->orderBy('created_at');
    }
}
