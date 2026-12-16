<?php

namespace App\Http\Middleware;

use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Only the OmniConnect support team (SUPPORT_AGENTS): these routes read tickets of every workspace. */
class EnsureSupportAgent
{
    public function handle(Request $request, Closure $next): Response
    {
        return $request->user()?->isSupportAgent()
            ? $next($request)
            : ApiResponse::error('You do not have permission to perform this action.', 403);
    }
}
