<?php

namespace App\Models;

/** Platform plan catalogue row (global). `amount` in paise; USD/EUR in cents. */
class SubscriptionPlan extends BaseModel
{
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'total_count' => 'integer',
            'amount_usd_cents' => 'integer',
            'amount_eur_cents' => 'integer',
            'is_active' => 'boolean',
            'entitlements' => 'array',
            'feature_highlights' => 'array',
        ];
    }

    public static function findFor(string $planName, string $billingCycle): ?self
    {
        return static::query()->where('plan_name', $planName)->where('billing_cycle', $billingCycle)->first();
    }
}
