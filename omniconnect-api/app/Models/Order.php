<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A WhatsApp catalog order placed by a customer (inbound `order` message). */
class Order extends TenantModel
{
    protected function casts(): array
    {
        return [
            'total_amount' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'paid_at' => 'datetime',
            'refunded_at' => 'datetime',
            'ordered_at' => 'datetime',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function paymentRequest(): BelongsTo
    {
        return $this->belongsTo(RazorpayPaymentRequest::class, 'payment_request_id');
    }

    public function creemPaymentRequest(): BelongsTo
    {
        return $this->belongsTo(CreemPaymentRequest::class, 'creem_payment_request_id');
    }

    /** Short human reference shown to customers, e.g. #0A9BA072. */
    public function reference(): string
    {
        return '#'.strtoupper(substr((string) $this->id, 0, 8));
    }
}
