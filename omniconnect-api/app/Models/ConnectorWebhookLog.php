<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConnectorWebhookLog extends TenantModel
{
    protected function casts(): array
    {
        return [
            'request_payload' => 'array',
            'status_code' => 'integer',
            'retries_count' => 'integer',
            'last_attempt_at' => 'datetime',
        ];
    }

    public function webhook(): BelongsTo
    {
        return $this->belongsTo(ConnectorWebhook::class, 'connector_webhook_id');
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
