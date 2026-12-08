<?php

use Illuminate\Support\Facades\Route;

/*
| All API routes live under /api/v1 (see bootstrap/app.php).
| Each feature group has its own file in routes/api/*.php — they are loaded here in name order.
| Authenticated tenant routes should use: Route::middleware(['auth:sanctum', 'business', 'business.required'])
*/

Route::get('health', fn () => \App\Support\ApiResponse::success(['status' => 'ok']));

foreach (glob(__DIR__.'/api/*.php') as $file) {
    require $file;
}
