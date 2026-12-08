<?php

namespace App\Http\Middleware;

use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Guards a public connector route behind a scope: RequireConnectorScope::class.':contacts:read' */
class RequireConnectorScope
{
    public function handle(Request $request, Closure $next, string ...$scope): Response
    {
        // Laravel splits middleware parameters on ',' only, so 'contacts:read' arrives intact.
        $required = implode(',', $scope);
        $granted = (array) $request->attributes->get('connector_scopes', []);
        if (! in_array($required, $granted, true)) {
            return ApiResponse::error("This API token is missing the required scope: {$required}.", 403, ['code' => 'INSUFFICIENT_SCOPE']);
        }

        return $next($request);
    }
}
