<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A person customers can book; optionally linked to a workspace member who signs in. */
class StaffMember extends TenantModel
{
    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'working_hours' => 'array', 'google_calendar_checked_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }
}
