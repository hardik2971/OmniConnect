<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A Creem checkout (single-use) or product page (multiple-use) raised on the merchant's own account. */
class CreemPaymentRequest extends TenantModel
{
    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'min_amount_cents' => 'integer',
            'suggested_amount_cents' => 'integer',
            'amount_received_cents' => 'integer',
            'payments_count' => 'integer',
            'metadata' => 'array',
            'expires_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(CreemPayment::class, 'creem_payment_request_id');
    }
}
