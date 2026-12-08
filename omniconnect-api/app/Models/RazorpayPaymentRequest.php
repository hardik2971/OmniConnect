<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A Razorpay UPI QR code or payment link created on the merchant's own account (table payment_requests). */
class RazorpayPaymentRequest extends TenantModel
{
    protected $table = 'payment_requests';

    protected function casts(): array
    {
        return [
            'amount_paise' => 'integer',
            'amount_received_paise' => 'integer',
            'payments_count' => 'integer',
            'notes' => 'array',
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
        return $this->hasMany(RazorpayPayment::class, 'payment_request_id');
    }
}
