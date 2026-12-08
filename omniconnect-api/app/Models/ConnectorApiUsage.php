<?php

namespace App\Models;

class ConnectorApiUsage extends TenantModel
{
    protected function casts(): array
    {
        return [
            'monthly_limit_snapshot' => 'integer',
            'total_calls' => 'integer',
            'successful_calls' => 'integer',
            'failed_calls' => 'integer',
            'rate_limited_calls' => 'integer',
            'last_call_at' => 'datetime',
        ];
    }
}
