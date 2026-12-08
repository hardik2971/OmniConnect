<?php

namespace App\Http\Middleware;

use App\Models\ConnectorApiToken;
use App\Services\Connectors\ConnectorApiLogService;
use App\Services\Connectors\ConnectorApiUsageService;
use App\Services\Connectors\ConnectorTokenService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Public connector API auth: `Authorization: Bearer <connector token>` → sha256 lookup →
 * active/not expired/not revoked → sets the Tenant and request attributes
 * (connector_token, business, connector_scopes). Everything downstream (scope 403s,
 * rate-limit 429s, validation, controller) is then audit-logged and counted in usage.
 */
class AuthenticateConnectorToken
{
    private const FAILURES = [
        'invalid' => ['TOKEN_INVALID', 'Invalid API token.'],
        'revoked' => ['TOKEN_REVOKED', 'This API token has been revoked.'],
        'expired' => ['TOKEN_EXPIRED', 'This API token has expired.'],
    ];

    public function __construct(
        private ConnectorTokenService $tokens,
        private ConnectorApiLogService $logs,
        private ConnectorApiUsageService $usage,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $header = (string) $request->header('Authorization', '');
        if (! str_starts_with($header, 'Bearer ')) {
            return ApiResponse::error('Missing or invalid Authorization header. Use: Authorization: Bearer <token>.', 401, ['code' => 'TOKEN_MISSING']);
        }
        $raw = trim(substr($header, 7));
        if ($raw === '') {
            return ApiResponse::error('Missing API token.', 401, ['code' => 'TOKEN_MISSING']);
        }

        $result = $this->tokens->authenticate($raw);
        if (! $result['ok']) {
            [$code, $message] = self::FAILURES[$result['reason']];

            return ApiResponse::error($message, 401, ['code' => $code]);
        }

        /** @var ConnectorApiToken $token */
        $token = $result['token'];
        $request->attributes->set('connector_token', $token);
        $request->attributes->set('connector_scopes', is_array($token->scopes) ? $token->scopes : []);
        $request->attributes->set('business', $result['business']);

        $start = microtime(true);
        $previous = Tenant::id();
        Tenant::set($token->business_id);
        try {
            $response = $next($request);
        } finally {
            Tenant::set($previous);
        }

        $this->record($request, $response, $token, (int) round((microtime(true) - $start) * 1000));

        return $response;
    }

    /** Audit log + monthly usage. Never throws. */
    private function record(Request $request, Response $response, ConnectorApiToken $token, int $ms): void
    {
        try {
            $status = $response->getStatusCode();
            $body = $response instanceof JsonResponse ? $response->getData(true) : null;
            $error = is_array($body) && ($body['success'] ?? null) === false ? mb_substr((string) ($body['message'] ?? ''), 0, 500) : null;

            $this->logs->create([
                'business_id' => $token->business_id,
                'token_id' => $token->id,
                'method' => $request->method(),
                'endpoint' => '/'.ltrim($request->path(), '/'),
                'status_code' => $status,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'response_time_ms' => $ms,
                'error_message' => $error,
                'request_body' => $this->safeBody($request),
                'response_summary' => $this->summarize($body),
            ]);

            $outcome = $status >= 200 && $status < 300 ? 'success' : ($status === 429 ? 'rate_limited' : 'error');
            $limits = $request->attributes->get('connector_limits');
            $this->usage->increment($token->business_id, $token->id, $outcome,
                $limits ? ['tier' => $limits['tier'], 'monthly_limit' => $limits['monthly_limit']] : null);
        } catch (\Throwable $e) {
            Log::error('Failed to record connector API call', ['error' => $e->getMessage()]);
        }
    }

    private function safeBody(Request $request): ?string
    {
        $body = $request->except(['business_id', 'whatsapp_business_account_id']);
        if (! $body || $request->isMethod('GET')) {
            return null;
        }
        $body = array_filter($body, fn ($v) => ! $v instanceof \Illuminate\Http\UploadedFile);
        $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $json === false ? null : mb_substr($json, 0, 2000);
    }

    private function summarize(?array $body): ?string
    {
        if (! is_array($body)) {
            return null;
        }
        if (isset($body['data']) && is_array($body['data']) && array_is_list($body['data'])) {
            $total = $body['pagination']['total'] ?? null;

            return 'array('.count($body['data']).')'.($total !== null ? " total:{$total}" : '');
        }
        if (isset($body['data']['id'])) {
            return 'id:'.$body['data']['id'];
        }
        if (($body['success'] ?? null) === false) {
            return mb_substr('error:'.($body['message'] ?? ''), 0, 300);
        }

        return 'ok';
    }
}
