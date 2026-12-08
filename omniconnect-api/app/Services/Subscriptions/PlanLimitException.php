<?php

namespace App\Services\Subscriptions;

use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * A plan gate refused the request. Renders itself as the reference's entitlement envelope:
 *  - 402 { data: { code: SUBSCRIPTION_REQUIRED, feature } }               no live subscription / trial
 *  - 403 { data: { code: PLAN_UPGRADE_REQUIRED, feature } }               feature not in the plan
 *  - 403 { data: { code: PLAN_LIMIT_REACHED, feature, limit, used } }    count cap reached
 * Thrown from services/controllers; Laravel calls render() before the global handlers.
 */
class PlanLimitException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status, public readonly array $data)
    {
        parent::__construct($message);
    }

    /**
     * Build from an EntitlementService::check()/checkLimit() result.
     * `$limitMessage` may use {limit} and {used} placeholders.
     */
    public static function fromCheck(array $result, string $feature, ?string $limitMessage = null, ?string $upgradeMessage = null): self
    {
        return match ($result['reason'] ?? null) {
            'subscription_required' => new self(
                'Your free trial has ended. Choose a plan to continue.', 402,
                ['code' => 'SUBSCRIPTION_REQUIRED', 'feature' => $feature]
            ),
            'plan_limit_reached' => new self(
                strtr($limitMessage ?? "You've reached your plan's limit ({limit}). Upgrade to add more.", [
                    '{limit}' => (string) ($result['limit'] ?? 0),
                    '{used}' => (string) ($result['used'] ?? 0),
                ]), 403,
                ['code' => 'PLAN_LIMIT_REACHED', 'feature' => $feature, 'limit' => $result['limit'] ?? null, 'used' => $result['used'] ?? null]
            ),
            default => new self(
                $upgradeMessage ?? 'Your current plan does not include this feature. Please upgrade to access it.', 403,
                ['code' => 'PLAN_UPGRADE_REQUIRED', 'feature' => $feature]
            ),
        };
    }

    public function render(): JsonResponse
    {
        return ApiResponse::error($this->getMessage(), $this->status, ['data' => $this->data]);
    }
}
