<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HubspotContactLink extends TenantModel
{
    protected function casts(): array
    {
        return ['last_synced_at' => 'datetime'];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }
}
