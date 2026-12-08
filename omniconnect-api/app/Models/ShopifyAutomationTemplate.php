<?php

namespace App\Models;

/** Per-event template choice: built-in default or a merchant-picked template + variable mapping. */
class ShopifyAutomationTemplate extends TenantModel
{
    protected function casts(): array
    {
        return ['variable_mapping' => 'array'];
    }
}
