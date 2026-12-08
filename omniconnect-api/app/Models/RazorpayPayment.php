<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A captured payment on the merchant's Razorpay account (table payments). Keyed on razorpay_payment_id. */
class RazorpayPayment extends TenantModel
{
    protected $table = 'payments';

    protected function casts(): array
    {
        return [
            'amount_paise' => 'integer',
            'fee_paise' => 'integer',
            'tax_paise' => 'integer',
            'refunded_amount_paise' => 'integer',
            'captured_at' => 'datetime',
            'refunded_at' => 'datetime',
        ];
    }

    public function paymentRequest(): BelongsTo
    {
        return $this->belongsTo(RazorpayPaymentRequest::class, 'payment_request_id');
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
