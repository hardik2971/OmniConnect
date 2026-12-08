<?php

namespace App\Models;

/** Idempotency ledger for platform-billing webhooks (Razorpay / Creem). */
class SubscriptionWebhookEvent extends BaseModel
{
    protected function casts(): array
    {
        return ['processed_at' => 'datetime'];
    }
}
