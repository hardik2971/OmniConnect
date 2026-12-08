<?php

use App\Http\Controllers\Api\V1\Campaigns\TrackedLinkRedirectController;
use Illuminate\Support\Facades\Route;

// Public click-tracking short links (no auth): GET /api/v1/r/{code} → 302 to the destination.
Route::get('r/{code}', TrackedLinkRedirectController::class)->where('code', '[A-Za-z0-9]{1,32}')->middleware('throttle:120,1');
