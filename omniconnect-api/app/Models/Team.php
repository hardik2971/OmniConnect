<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Team extends TenantModel
{
    protected function casts(): array
    {
        return ['is_default' => 'boolean'];
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->using(TeamUser::class)->withPivot('id')->withTimestamps();
    }
}
