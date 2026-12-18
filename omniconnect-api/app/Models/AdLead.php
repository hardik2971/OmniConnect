<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A chat that started from a click-to-WhatsApp ad (or a post with a WhatsApp button), or a filled-in Meta Instant Form (source_type form). */
class AdLead extends TenantModel
{
    protected function casts(): array
    {
        return ['referred_at' => 'datetime', 'answers' => 'array'];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }
}
