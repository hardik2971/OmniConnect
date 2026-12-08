<?php

namespace App\Http\Middleware;

use App\Support\ApiResponse;
use App\Support\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sets the active tenant from the Sanctum token (personal_access_tokens.business_id),
 * verifies the user still belongs to it, and rejects tokens issued before an invalidation cutoff.
 */
class ResolveBusiness
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $token = $user?->currentAccessToken();
        if (! $user || ! $token) {
            return ApiResponse::error('Unauthenticated.', 401);
        }

        if (! $user->is_active) {
            return ApiResponse::error('Your account is disabled.', 403);
        }

        $businessId = $token->business_id ?? $user->current_business_id;
        if ($businessId) {
            $membership = $user->membership($businessId);
            if (! $membership || ! $membership->is_active) {
                return ApiResponse::error('You no longer have access to this business.', 403);
            }

            $business = $membership->business;
            $cutoffs = array_filter([$user->tokens_invalidated_at, $business?->tokens_invalidated_at]);
            foreach ($cutoffs as $cutoff) {
                if ($token->created_at && $token->created_at->lt($cutoff)) {
                    return ApiResponse::error('Session expired. Please sign in again.', 401);
                }
            }

            Tenant::set($businessId);
            $request->attributes->set('business', $business);
            $request->attributes->set('roles', $membership->roles ?? []);
        }

        return $next($request);
    }
}
