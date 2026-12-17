<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShopifyOrder extends TenantModel
{
    protected function casts(): array
    {
        return [
            'line_items' => 'array',
            'tracking' => 'array',
            'details' => 'array',
            'ordered_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'total_price' => 'decimal:2',
            'confirmation_sent_at' => 'datetime',
            'shipment_sent_at' => 'datetime',
            'in_progress_sent_at' => 'datetime',
            'on_hold_sent_at' => 'datetime',
            'delivered_sent_at' => 'datetime',
            'payment_pending_sent_at' => 'datetime',
            'payment_received_sent_at' => 'datetime',
            'cod_sent_at' => 'datetime',
        ];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }
}
