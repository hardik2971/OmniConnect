<?php

namespace App\Http\Middleware;

use App\Services\Subscriptions\EntitlementService;
use App\Services\Subscriptions\PlanLimitException;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Plan gate (port of entitlement.middleware requireFeature / requireIntegrationSlot).
 * Usage: ->middleware(EnsureEntitlement::class.':scheduled_reports') — after `business`.
 * Param = any key EntitlementService::check() understands (feature, limit key, 'access',
 * 'integration:<key>', 'chatbot_node:<type>').
 *
 *  - no live subscription / trial expired → 402 { code: SUBSCRIPTION_REQUIRED }
 *  - feature not in plan                  → 403 { code: PLAN_UPGRADE_REQUIRED }
 *  - count limit reached                  → 403 { code: PLAN_LIMIT_REACHED, limit, used }
 */
class EnsureEntitlement
{
    public function __construct(private readonly EntitlementService $entitlements) {}

    public function handle(Request $request, Closure $next, string $feature = 'access'): Response
    {
        $businessId = Tenant::id();
        if (! $businessId) {
            return ApiResponse::error('No business account linked to this user.', 403);
        }

        $result = $this->entitlements->gate($businessId, $feature);
        if ($result['allowed']) {
            return $next($request);
        }

        $result['plan'] ??= $this->entitlements->currentTier($businessId);

        return PlanLimitException::fromCheck($result, $feature)->render();
    }
}
