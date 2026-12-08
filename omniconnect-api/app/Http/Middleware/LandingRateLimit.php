<?php

namespace App\Http\Middleware;

use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/** Per-client limit for the public landing-notification routes: 60 requests / minute / IP. */
class LandingRateLimit
{
    public const MAX_PER_MINUTE = 60;

    public function handle(Request $request, Closure $next): Response
    {
        $key = 'landing-notifications:'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, self::MAX_PER_MINUTE)) {
            return ApiResponse::error('Too many requests. Please try again shortly.', 429, ['data' => null])
                ->header('Retry-After', (string) RateLimiter::availableIn($key));
        }
        RateLimiter::hit($key, 60);

        return $next($request);
    }
}
