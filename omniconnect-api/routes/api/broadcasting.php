<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;

/*
 * Reverb / Pusher private-channel authorisation for SPA clients using Sanctum bearer tokens:
 * POST /api/v1/broadcasting/auth (socket_id + channel_name). Channel rules live in routes/channels.php.
 */
Route::middleware('auth:sanctum')->match(['get', 'post'], 'broadcasting/auth', function (Request $request) {
    return Broadcast::auth($request);
})->middleware('throttle:120,1');
