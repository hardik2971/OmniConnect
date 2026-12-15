<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets any website's browser call the chat widget API (and nothing else). No cookies are involved; which websites may
 * use a widget is checked per widget, against the Origin header.
 */
class WidgetCors
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('api/v1/widget/*')) {
            return $next($request);
        }
        $response = $request->isMethod('OPTIONS') ? response('', 204) : $next($request);
        $response->headers->set('Access-Control-Allow-Origin', '*');
        $response->headers->set('Access-Control-Allow-Methods', 'GET, POST, OPTIONS');
        $response->headers->set('Access-Control-Allow-Headers', 'Content-Type, Accept, X-Visitor-Token');
        $response->headers->set('Access-Control-Max-Age', '86400');

        return $response;
    }
}
