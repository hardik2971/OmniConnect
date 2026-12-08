<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A reusable drip template: ordered template steps with delays / send windows. */
class Drip extends TenantModel
{
    use SoftDeletes;

    protected function casts(): array
    {
        return ['stop_on_reply' => 'boolean', 'is_active' => 'boolean'];
    }

    public function messages(): HasMany
    {
        return $this->hasMany(DripMessage::class)->orderBy('sort_order');
    }
}
