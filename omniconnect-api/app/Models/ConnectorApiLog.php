<?php

namespace App\Models;

class ConnectorApiLog extends TenantModel
{
    protected function casts(): array
    {
        return ['status_code' => 'integer', 'response_time_ms' => 'integer'];
    }
}
