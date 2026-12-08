<?php

namespace App\Models;

/** Per-event custom template config for catalog-order automations. */
class CatalogOrderAutomationTemplate extends TenantModel
{
    protected function casts(): array
    {
        return ['variable_mapping' => 'array'];
    }
}
