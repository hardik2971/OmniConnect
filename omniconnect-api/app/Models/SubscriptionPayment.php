<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A charge against a platform subscription. `amount` in the currency's smallest unit. */
class SubscriptionPayment extends TenantModel
{
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'payment_date' => 'datetime',
        ];
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class)->withoutGlobalScope('business');
    }
}
