<?php

namespace App\Http\Middleware;

use App\Services\Connectors\ConnectorApiLimitService;
use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Monthly quota + short-window per-group rate limit for the public connector API.
 * Runs after AuthenticateConnectorToken and RequireConnectorScope. Sets X-RateLimit-* and
 * X-MonthlyLimit-* headers. Fails OPEN on an internal limiter error.
 */
class EnforceConnectorApiLimits
{
    public function __construct(private ConnectorApiLimitService $limits) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->attributes->get('connector_token');
        if (! $token) {
            return ApiResponse::error('Missing API token.', 401, ['code' => 'TOKEN_MISSING']);
        }

        try {
            $result = $this->limits->assertAllowed($token->business_id, $token->id, '/'.$request->path());
        } catch (\Throwable $e) {
            Log::error('Connector API limit check failed; allowing request (fail-open)', ['error' => $e->getMessage()]);

            return $next($request);
        }

        $request->attributes->set('connector_limits', $result['limits']);
        $headers = $this->headers($result);

        if ($result['allowed']) {
            $response = $next($request);
            foreach ($headers as $k => $v) {
                $response->headers->set($k, $v);
            }

            return $response;
        }

        $response = match ($result['reason']) {
            'subscription_inactive' => ApiResponse::error('Your subscription is inactive or your trial has expired. Please subscribe to continue using the API.', 403, ['code' => 'SUBSCRIPTION_INACTIVE']),
            'monthly_limit_exceeded' => ApiResponse::error('Monthly API limit exceeded for your current subscription plan.', 429, ['code' => 'MONTHLY_API_LIMIT_EXCEEDED']),
            default => ApiResponse::error('Too many API requests. Please try again later.', 429, ['code' => 'API_RATE_LIMIT_EXCEEDED']),
        };
        foreach ($headers as $k => $v) {
            $response->headers->set($k, $v);
        }
        if (isset($result['rate']) && ! $result['rate']['allowed']) {
            $response->headers->set('Retry-After', (string) max(1, $result['rate']['reset_at']->getTimestamp() - time()));
        }

        return $response;
    }

    private function headers(array $r): array
    {
        $h = [];
        if (isset($r['monthly']) && $r['monthly']['limit'] !== null) {
            $h['X-MonthlyLimit-Limit'] = (string) $r['monthly']['limit'];
            $h['X-MonthlyLimit-Used'] = (string) $r['monthly']['used'];
            $h['X-MonthlyLimit-Remaining'] = (string) max(0, $r['monthly']['limit'] - $r['monthly']['used']);
        }
        if (isset($r['rate'])) {
            $h['X-RateLimit-Limit'] = (string) $r['rate']['limit'];
            $h['X-RateLimit-Remaining'] = (string) $r['rate']['remaining'];
            $h['X-RateLimit-Reset'] = (string) $r['rate']['reset_at']->getTimestamp();
        }

        return $h;
    }
}
