<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A paid Creem transaction on the merchant's account. Keyed on creem_transaction_id. */
class CreemPayment extends TenantModel
{
    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'amount_paid_cents' => 'integer',
            'tax_cents' => 'integer',
            'discount_cents' => 'integer',
            'refunded_amount_cents' => 'integer',
            'captured_at' => 'datetime',
            'refunded_at' => 'datetime',
        ];
    }

    public function creemPaymentRequest(): BelongsTo
    {
        return $this->belongsTo(CreemPaymentRequest::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
