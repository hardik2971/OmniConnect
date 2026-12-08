<?php

namespace App\Models;

/** Global product feature flag. */
class FeatureFlag extends BaseModel
{
    protected function casts(): array
    {
        return ['enabled' => 'boolean'];
    }
}
