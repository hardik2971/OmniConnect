<?php

namespace App\Http\Middleware;

use App\Support\ApiResponse;
use App\Support\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Requires an active business (tenant) on the request. */
class EnsureBusiness
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! Tenant::id()) {
            return ApiResponse::error('Select a business account first.', 409);
        }

        return $next($request);
    }
}
