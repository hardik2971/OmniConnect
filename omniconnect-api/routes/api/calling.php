<?php

use App\Http\Controllers\Api\V1\Calling\CallingController as C;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'business', 'business.required'])->prefix('calling')->group(function () {
    Route::get('settings', [C::class, 'settings']);
    Route::patch('settings', [C::class, 'updateSettings'])->middleware('role:administrator');
    Route::get('permissions', [C::class, 'permissions']);
    Route::get('readiness', [C::class, 'readiness']);
    Route::get('calls', [C::class, 'index'])->middleware('role:operator,dashboard_viewer');
    Route::get('calls/export', [C::class, 'export'])->middleware(['role:operator,dashboard_viewer', 'throttle:20,1']);
    Route::get('calls/{id}', [C::class, 'show'])->whereUuid('id')->middleware('role:operator,dashboard_viewer');
    Route::middleware('role:operator')->group(function () {
        Route::post('initiate', [C::class, 'initiate'])->middleware('throttle:30,1');
        Route::post('calls/{id}/answer', [C::class, 'answer'])->whereUuid('id');
        Route::post('calls/{id}/end', [C::class, 'end'])->whereUuid('id');
        Route::post('calls/{id}/recording', [C::class, 'recording'])->whereUuid('id')->middleware('throttle:20,1');
        Route::post('_simulate/incoming', [C::class, 'simulateIncoming']);
    });
});
