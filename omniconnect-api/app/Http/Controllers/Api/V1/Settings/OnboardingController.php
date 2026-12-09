<?php

namespace App\Http\Controllers\Api\V1\Settings;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;

/** First-run onboarding state of the active business (also exposed as business.onboarding_completed in /auth/me). */
class OnboardingController extends Controller
{
    public function show(): JsonResponse
    {
        return ApiResponse::success($this->payload($this->business()));
    }

    /** Marks onboarding done. Idempotent: the first completion time is kept. */
    public function complete(): JsonResponse
    {
        $b = $this->business();
        if (! $b->onboarding_completed_at) {
            $b->forceFill(['onboarding_completed_at' => now()])->save();
        }

        return ApiResponse::success($this->payload($b->fresh()), 'Onboarding completed');
    }

    private function business(): Business
    {
        return Business::findOrFail(Tenant::idOrFail());
    }

    private function payload(Business $b): array
    {
        return ['onboarding_completed' => $b->onboarding_completed, 'onboarding_completed_at' => $b->onboarding_completed_at?->toIso8601String()];
    }
}
