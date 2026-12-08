<?php

namespace App\Http\Controllers\Api\V1\Commerce;

use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Small shared helpers for the Commerce controllers. */
trait Concerns
{
    protected function perPage(Request $request): int
    {
        return min(max((int) $request->query('per_page', $request->query('limit', 20)), 1), 100);
    }

    /** Map a service result {ok, error, status?} to an error envelope. */
    protected function fail(array $result, string $fallback = 'Request failed.'): JsonResponse
    {
        return ApiResponse::error($result['error'] ?? $fallback, $result['status'] ?? 400);
    }

    /**
     * Plan gate via the subscriptions module's EntitlementService when it is installed
     * (guarded so Commerce keeps working on a database without the billing tables).
     * Returns an error envelope when blocked, null when allowed.
     */
    protected function entitlementBlock(string $businessId, string $feature): ?JsonResponse
    {
        $class = 'App\\Services\\Subscriptions\\EntitlementService';
        if (! class_exists($class)) {
            return null;
        }
        try {
            $check = app($class)->check($businessId, $feature);
        } catch (\Throwable) {
            return null;
        }
        if ($check['allowed'] ?? true) {
            return null;
        }

        return match ($check['reason'] ?? null) {
            'subscription_required' => ApiResponse::error('Your free trial has ended. Choose a plan to continue.', 402,
                ['data' => ['code' => 'SUBSCRIPTION_REQUIRED', 'feature' => $feature]]),
            'plan_limit_reached' => ApiResponse::error("You've reached your plan's limit ({$check['limit']}). Upgrade to add more.", 403,
                ['data' => ['code' => 'PLAN_LIMIT_REACHED', 'feature' => $feature, 'limit' => $check['limit'] ?? null, 'used' => $check['used'] ?? null]]),
            default => ApiResponse::error('Your current plan does not include this feature. Please upgrade to access it.', 403,
                ['data' => ['code' => 'PLAN_UPGRADE_REQUIRED', 'feature' => $feature]]),
        };
    }
}
