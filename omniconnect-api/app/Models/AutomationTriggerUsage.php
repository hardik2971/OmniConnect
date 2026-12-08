<?php

namespace App\Models;

/** Monthly automation-trigger usage per business (one row per business + YYYY-MM). */
class AutomationTriggerUsage extends TenantModel
{
    protected function casts(): array
    {
        return [
            'count' => 'integer',
            'last_triggered_at' => 'datetime',
        ];
    }
}
