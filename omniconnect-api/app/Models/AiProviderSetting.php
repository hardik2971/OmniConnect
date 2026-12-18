<?php

namespace App\Models;

/** Which AI provider/model a workspace uses by default and per feature, and its spending limits. One row per business. */
class AiProviderSetting extends TenantModel
{
    protected function casts(): array
    {
        return ['feature_overrides' => 'array', 'limits' => 'array'];
    }
}
