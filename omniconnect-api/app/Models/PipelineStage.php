<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PipelineStage extends TenantModel
{
    public const OPEN = 'open';

    public const WON = 'won';

    public const LOST = 'lost';

    protected function casts(): array
    {
        return ['probability' => 'integer', 'rotting_days' => 'integer', 'position' => 'integer'];
    }

    public function pipeline(): BelongsTo
    {
        return $this->belongsTo(Pipeline::class);
    }

    public function deals(): HasMany
    {
        return $this->hasMany(Deal::class, 'stage_id');
    }
}
