<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WoocommerceOrder extends TenantModel
{
    protected $hidden = ['messages_sent', 'external_id'];

    protected function casts(): array
    {
        return [
            'total_price' => 'decimal:2',
            'discount_total' => 'decimal:2',
            'line_items' => 'array',
            'messages_sent' => 'array',
            'ordered_at' => 'datetime',
            'external_updated_at' => 'datetime',
        ];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }
}
