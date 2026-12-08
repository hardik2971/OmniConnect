<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

/** A branded short link (…/api/v1/r/{short_code}) standing in for a template URL button. */
class TrackedLink extends TenantModel
{
    protected function casts(): array
    {
        return ['click_count' => 'integer', 'button_index' => 'integer', 'last_clicked_at' => 'datetime'];
    }

    public function clicks(): HasMany
    {
        return $this->hasMany(TrackedLinkClick::class);
    }
}
