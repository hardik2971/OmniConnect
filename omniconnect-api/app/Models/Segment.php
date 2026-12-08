<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Segment extends TenantModel
{
    protected function casts(): array
    {
        return ['filters' => 'array'];
    }

    public function contacts(): BelongsToMany
    {
        return $this->belongsToMany(Contact::class, 'segment_contacts')->withPivot('excluded')->withTimestamps();
    }
}
