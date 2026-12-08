<?php

namespace App\Console\Commands\Subscriptions;

use App\Models\Subscription;
use App\Services\Subscriptions\ShopifyBillingService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/** End Shopify-billed plans cancelled "at period end" just before renewal (port of shopify-billing-scheduler, 5 min). */
class ApplyShopifyScheduledCancels extends Command
{
    protected $signature = 'subscriptions:apply-shopify-cancels';

    protected $description = 'Cancel Shopify-billed plans flagged cancel_at_cycle_end whose period is about to renew';

    public function handle(ShopifyBillingService $service): int
    {
        if (! ShopifyBillingService::connectionClass() || ! config('services.shopify.api_key')) {
            return self::SUCCESS;
        }
        $due = Subscription::system()->where('provider', 'shopify')->where('status', 'active')->where('cancel_at_cycle_end', true)
            ->where(fn ($q) => $q->whereNull('current_end')->orWhere('current_end', '<=', now()->addSeconds(ShopifyBillingService::CANCEL_LEAD_SECONDS)))
            ->get();
        foreach ($due as $subscription) {
            try {
                $service->applyScheduledCancel($subscription);
            } catch (\Throwable $e) {
                Log::error('[shopify-billing] failed to end a plan at period end', ['subscription_id' => $subscription->id, 'error' => $e->getMessage()]);
            }
        }
        $this->info("Checked {$due->count()} subscription(s).");

        return self::SUCCESS;
    }
}
