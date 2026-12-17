<?php

namespace App\Models;

/** Which AI provider/model a workspace uses by default and per feature. One row per business. */
class AiProviderSetting extends TenantModel
{
    protected function casts(): array
    {
        return ['feature_overrides' => 'array'];
    }
}
