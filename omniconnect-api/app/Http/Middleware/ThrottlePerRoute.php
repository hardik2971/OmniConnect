<?php

namespace App\Http\Middleware;

use Illuminate\Routing\Middleware\ThrottleRequests;

/**
 * `throttle:10,1` with a counter per route for signed-in people. Laravel keeps one counter per person
 * for all such routes, so a burst on one screen used to block an unrelated one with a lower limit.
 * Signed-out requests (login, sign-up…) still share one counter per address.
 */
class ThrottlePerRoute extends ThrottleRequests
{
    protected function resolveRequestSignature($request)
    {
        $signature = parent::resolveRequestSignature($request);

        return $request->user() && $request->route() ? $signature.'|'.$request->method().' '.$request->route()->uri() : $signature;
    }
}
