<?php

namespace App\Http\Middleware;

use App\Enums\Role;
use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Usage: ->middleware('role:broadcast_manager,template_manager'). Owner/administrator always pass. */
class EnsureRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $held = (array) $request->attributes->get('roles', []);
        if (array_intersect($held, Role::superRoles()) || array_intersect($held, $roles)) {
            return $next($request);
        }

        return ApiResponse::error('You do not have permission to perform this action.', 403);
    }
}
