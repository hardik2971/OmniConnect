<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A rule-triggered multi-step follow-up journey. */
class Sequence extends TenantModel
{
    use SoftDeletes;

    protected function casts(): array
    {
        return ['stop_on_reply' => 'boolean', 'is_active' => 'boolean'];
    }

    public function steps(): HasMany
    {
        return $this->hasMany(SequenceStep::class)->orderBy('sort_order');
    }
}
