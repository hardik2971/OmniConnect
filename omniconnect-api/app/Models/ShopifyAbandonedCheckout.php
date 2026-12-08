<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShopifyAbandonedCheckout extends TenantModel
{
    protected function casts(): array
    {
        return [
            'line_items' => 'array',
            'total_price' => 'decimal:2',
            'job_scheduled' => 'boolean',
            'marketing_opted_out' => 'boolean',
            'marketing_consent' => 'boolean',
            'scheduled_for' => 'datetime',
            'recovery_sent_at' => 'datetime',
        ];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }
}
