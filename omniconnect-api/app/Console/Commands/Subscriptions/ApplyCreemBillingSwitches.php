<?php

namespace App\Console\Commands\Subscriptions;

use App\Models\Subscription;
use App\Services\Subscriptions\CreemBillingClient;
use App\Services\Subscriptions\CreemBillingService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/** Apply Creem billing-cycle switches whose paid period is about to end (port of creem-billing-switch-scheduler, 5 min). */
class ApplyCreemBillingSwitches extends Command
{
    protected $signature = 'subscriptions:apply-creem-switches';

    protected $description = 'Move Creem subscriptions onto their scheduled billing cycle near period end';

    public function handle(CreemBillingClient $creem, CreemBillingService $service): int
    {
        if (! $creem->isConfigured()) {
            return self::SUCCESS;
        }
        $due = Subscription::system()->where('provider', 'creem')->where('status', 'active')
            ->whereNotNull('scheduled_billing_cycle')
            ->where(fn ($q) => $q->whereNull('current_end')->orWhere('current_end', '<=', now()->addSeconds(CreemBillingService::SWITCH_LEAD_SECONDS)))
            ->get();
        foreach ($due as $subscription) {
            try {
                $service->applyScheduledSwitch($subscription);
            } catch (\Throwable $e) {
                Log::error('[creem-billing-switch] failed to apply a scheduled switch', ['subscription_id' => $subscription->id, 'error' => $e->getMessage()]);
            }
        }
        $this->info("Checked {$due->count()} subscription(s).");

        return self::SUCCESS;
    }
}
