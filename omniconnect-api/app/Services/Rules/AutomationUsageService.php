<?php

namespace App\Services\Rules;

use App\Models\AutomationTriggerUsage;
use App\Services\Subscriptions\EntitlementService;
use Illuminate\Support\Facades\Log;

/**
 * Monthly automation-trigger usage: every rule fire bumps the business's current-month
 * counter; the plan's `automation_triggers_per_month` limit is enforced against it.
 */
class AutomationUsageService
{
    public const LIMIT_KEY = 'automation_triggers_per_month';

    public static function currentMonthKey(): string
    {
        return now()->format('Y-m');
    }

    /** Best-effort increment: a tracking failure never breaks automation execution. */
    public function record(string $businessId): void
    {
        try {
            $row = AutomationTriggerUsage::withoutGlobalScope('business')->firstOrCreate(
                ['business_id' => $businessId, 'month_key' => self::currentMonthKey()],
                ['count' => 0]
            );
            $row->newQuery()->withoutGlobalScope('business')->whereKey($row->id)->increment('count', 1, ['last_triggered_at' => now()]);
        } catch (\Throwable $e) {
            Log::error('[automation-usage] failed to record trigger', ['business_id' => $businessId, 'error' => $e->getMessage()]);
        }
    }

    public function count(string $businessId): int
    {
        return (int) (AutomationTriggerUsage::withoutGlobalScope('business')
            ->where('business_id', $businessId)
            ->where('month_key', self::currentMonthKey())
            ->value('count') ?? 0);
    }

    /** Null limit = unlimited. Fails open so a lookup hiccup never disables every automation. */
    public function isLimitReached(string $businessId): bool
    {
        try {
            if (! class_exists(EntitlementService::class)) {
                return false;
            }
            $limit = app(EntitlementService::class)->limitFor($businessId, self::LIMIT_KEY);
            if ($limit === null) {
                return false;
            }

            return $this->count($businessId) >= $limit;
        } catch (\Throwable $e) {
            Log::error('[automation-usage] limit check failed', ['business_id' => $businessId, 'error' => $e->getMessage()]);

            return false;
        }
    }
}
