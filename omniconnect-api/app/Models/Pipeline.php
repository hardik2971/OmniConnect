<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

class Pipeline extends TenantModel
{
    protected function casts(): array
    {
        return ['is_default' => 'boolean', 'position' => 'integer'];
    }

    public function stages(): HasMany
    {
        return $this->hasMany(PipelineStage::class)->orderBy('position');
    }

    public function deals(): HasMany
    {
        return $this->hasMany(Deal::class);
    }
}
