<?php

namespace App\Models;

/** Every verified merchant Razorpay webhook delivery, keyed on its event id (idempotency). System table. */
class RazorpayWebhookEvent extends BaseModel
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'processed_at' => 'datetime'];
    }
}
