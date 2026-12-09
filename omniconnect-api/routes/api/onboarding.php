<?php

use App\Http\Controllers\Api\V1\Settings\OnboardingController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'business', 'business.required'])->prefix('onboarding')->group(function () {
    Route::get('/', [OnboardingController::class, 'show']);
    // The owner runs onboarding; administrators may finish it too.
    Route::post('complete', [OnboardingController::class, 'complete'])->middleware('role:administrator');
});
