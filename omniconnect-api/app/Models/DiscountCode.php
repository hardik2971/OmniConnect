<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A promo code customers use on WhatsApp orders, orders added by hand and, when connected, in the WooCommerce store. */
class DiscountCode extends TenantModel
{
    public const PERCENT = 'percent';

    public const FIXED = 'fixed';

    protected function casts(): array
    {
        return [
            'value' => 'decimal:2',
            'min_order_amount' => 'decimal:2',
            'max_uses' => 'integer',
            'once_per_customer' => 'boolean',
            'is_active' => 'boolean',
            'expires_at' => 'datetime',
        ];
    }

    /** Orders holding this code. A cancelled order gives its use back. */
    public function uses(): HasMany
    {
        return $this->hasMany(Order::class)->where('status', '<>', 'cancelled');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** "20% off" or "INR 500.00 off". */
    public function label(): string
    {
        return $this->type === self::PERCENT
            ? rtrim(rtrim((string) $this->value, '0'), '.').'% off'
            : trim($this->currency.' '.number_format((float) $this->value, 2)).' off';
    }
}
