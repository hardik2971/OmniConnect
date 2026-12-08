<?php

namespace App\Models;

/** Custom per-business connector API limits (wins over the plan when is_custom_override + in window). */
class ConnectorApiBusinessLimit extends TenantModel
{
    protected function casts(): array
    {
        return [
            'is_custom_override' => 'boolean',
            'effective_from' => 'datetime',
            'effective_until' => 'datetime',
        ];
    }
}
