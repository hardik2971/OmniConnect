<?php

namespace App\Services\Subscriptions;

use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * A plan gate refused the request. Renders itself as the reference's entitlement envelope:
 *  - 402 { data: { code: SUBSCRIPTION_REQUIRED, feature } }                                 no live subscription / trial
 *  - 403 { data: { code: PLAN_UPGRADE_REQUIRED, feature, current_plan, required_plan } }    feature not in the plan
 *  - 403 { data: { code: PLAN_LIMIT_REACHED, feature, limit, used, current_plan, required_plan } } count cap reached
 * `required_plan` is the cheapest tier that would allow it (null when none does). The message names it.
 * Thrown from services/controllers; Laravel calls render() before the global handlers.
 */
class PlanLimitException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status, public readonly array $data)
    {
        parent::__construct($message);
    }

    /**
     * Build from an EntitlementService::check()/checkLimit() result (`plan` = the current tier, when known).
     * `$limitMessage` may use {limit} and {used} placeholders.
     */
    public static function fromCheck(array $result, string $feature, ?string $limitMessage = null, ?string $upgradeMessage = null): self
    {
        $current = $result['plan'] ?? null;

        return match ($result['reason'] ?? null) {
            'subscription_required' => new self(
                'Your free trial has ended. Choose a plan to continue.', 402,
                ['code' => 'SUBSCRIPTION_REQUIRED', 'feature' => $feature]
            ),
            'plan_limit_reached' => (function () use ($result, $feature, $limitMessage, $current) {
                $needed = (int) ($result['needed'] ?? (($result['used'] ?? 0) + 1));
                $required = $current ? PlanCatalog::lowestTierAllowing($feature, $needed, $current) : null;
                $ownLimit = $current ? (PlanCatalog::tierEntitlements($current)['limits'][$feature] ?? null) : null;
                if ($current && ($ownLimit === null || $needed <= $ownLimit)) {
                    $required = null; // the tier allows it in the catalogue; this plan row was changed by hand
                }
                $message = strtr($limitMessage ?? "You've reached your plan's limit ({limit}). Upgrade to add more.", [
                    '{limit}' => (string) ($result['limit'] ?? 0),
                    '{used}' => (string) ($result['used'] ?? 0),
                ]);
                if ($required) {
                    $message = rtrim($message).' The '.PlanCatalog::tierName($required).' plan allows more.';
                }

                return new self($message, 403, [
                    'code' => 'PLAN_LIMIT_REACHED', 'feature' => $feature, 'limit' => $result['limit'] ?? null, 'used' => $result['used'] ?? null,
                    'current_plan' => $current, 'required_plan' => $required,
                ]);
            })(),
            default => (function () use ($feature, $upgradeMessage, $current) {
                $required = PlanCatalog::lowestTierWith($feature);
                if ($required !== null && $current !== null && PlanCatalog::rank($required) <= PlanCatalog::rank($current)) {
                    $required = null; // the tier has it in the catalogue; this plan row was changed by hand
                }
                $message = $upgradeMessage ?? ($required
                    ? PlanCatalog::label($feature).' is included from the '.PlanCatalog::tierName($required).' plan. Upgrade to use it.'
                    : 'Your current plan does not include this feature. Please upgrade to access it.');
                if ($upgradeMessage !== null && $required) {
                    $message = rtrim($message).' It is included from the '.PlanCatalog::tierName($required).' plan.';
                }

                return new self($message, 403, [
                    'code' => 'PLAN_UPGRADE_REQUIRED', 'feature' => $feature, 'current_plan' => $current, 'required_plan' => $required,
                ]);
            })(),
        };
    }

    public function render(): JsonResponse
    {
        return ApiResponse::error($this->getMessage(), $this->status, ['data' => $this->data]);
    }
}
