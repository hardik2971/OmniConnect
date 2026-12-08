<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A business's platform subscription (Razorpay, Creem or Shopify billed). */
class Subscription extends TenantModel
{
    use SoftDeletes;

    protected function casts(): array
    {
        return [
            'current_start' => 'datetime',
            'current_end' => 'datetime',
            'charge_at' => 'datetime',
            'quantity' => 'integer',
            'total_count' => 'integer',
            'paid_count' => 'integer',
            'remaining_count' => 'integer',
            'cancel_at_cycle_end' => 'boolean',
            'notes' => 'array',
        ];
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SubscriptionPayment::class)->withoutGlobalScope('business');
    }

    /** System-context query (webhooks, schedulers): no tenant scope. */
    public static function system()
    {
        return static::withoutGlobalScope('business');
    }
}
