<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A merchant catalog product (Commerce → Products). */
class Product extends TenantModel
{
    protected $hidden = ['external_id', 'external_updated_at', 'store_seen_at'];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'sale_price' => 'decimal:2',
            'stock' => 'integer',
            'is_active' => 'boolean',
            'meta_synced_at' => 'datetime',
            'external_updated_at' => 'datetime',
            'store_seen_at' => 'datetime',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** The id this product carries in the Meta catalog (and in inbound order messages). */
    public function catalogRetailerId(): string
    {
        return (string) ($this->retailer_id ?: ($this->sku ?: $this->id));
    }

    /** The price a customer pays: the sale price when one is set, else the regular price. */
    public function effectivePrice(): float
    {
        return (float) ($this->sale_price !== null && (float) $this->sale_price > 0 ? $this->sale_price : $this->price);
    }
}
