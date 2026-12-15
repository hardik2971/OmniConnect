<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A chat that started from a click-to-WhatsApp ad (or a post with a WhatsApp button). */
class AdLead extends TenantModel
{
    protected function casts(): array
    {
        return ['referred_at' => 'datetime'];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }
}
