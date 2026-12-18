<?php

namespace App\Http\Controllers\Api\V1\Connectors;

use App\Http\Controllers\Controller;
use App\Models\ConnectorApiToken;
use App\Services\Connectors\ConnectorApiLimitService;
use App\Services\Connectors\ConnectorApiLogService;
use App\Services\Connectors\ConnectorScopes;
use App\Services\Connectors\ConnectorTokenService;
use App\Services\Subscriptions\EntitlementService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Connectors → API: token management, audit logs, usage and limits (dashboard side). */
class ConnectorApiController extends Controller
{
    public function __construct(
        private ConnectorTokenService $tokens,
        private ConnectorApiLogService $logs,
        private ConnectorApiLimitService $limits,
    ) {}

    public function scopes(): JsonResponse
    {
        return ApiResponse::success(ConnectorScopes::groups(), 'Connector scopes fetched successfully.');
    }

    /**
     * Paginated tokens (`data` is still the array of token rows, now with `pagination`), filtered by
     * `status` = active (default) | expired | revoked | all, plus `counts` per status.
     */
    public function tokens(Request $request): JsonResponse
    {
        $request->validate([
            'status' => ['nullable', Rule::in(ConnectorTokenService::STATUSES)],
            'search' => ['nullable', 'string', 'max:255'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $res = ApiResponse::paginated($this->tokens->paginate($request->query()), 'API tokens fetched successfully.');

        return $res->setData($res->getData(true) + ['counts' => $this->tokens->statusCounts()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', 'regex:/\S/'],
            'scopes' => ['required', 'array', 'min:1'],
            'scopes.*' => ['string', Rule::in(ConnectorScopes::all())],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ] + self::allowedIpRules());
        $this->assertAllowListInPlan($data['allowed_ips'] ?? []);
        $this->assertKeyInPlan();

        $created = $this->tokens->create($data['name'], $data['scopes'], $data['expires_at'] ?? null, $request->user()?->id, $data['allowed_ips'] ?? []);

        return ApiResponse::created($created, 'API token created successfully. Copy it now — it will not be shown again.');
    }

    /** Pause or resume a token, or change which IP addresses may use it (an empty list allows any address). */
    public function update(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'allowed_ips' => [$request->has('is_active') ? 'sometimes' : 'present', 'array', 'max:50'],
            'is_active' => ['sometimes', 'required', 'boolean'],
        ] + self::allowedIpRules());
        $this->assertAllowListInPlan($data['allowed_ips'] ?? []);
        $token = $this->tokens->update($id, $data);

        return $token
            ? ApiResponse::success($token, 'API token updated successfully.')
            : ApiResponse::error('API token not found.', 404);
    }

    private static function allowedIpRules(): array
    {
        return [
            'allowed_ips' => ['sometimes', 'nullable', 'array', 'max:50'],
            'allowed_ips.*' => ['required', 'string', function (string $attribute, mixed $value, \Closure $fail) {
                if (! is_string($value) || ! ConnectorTokenService::isValidIpRange($value)) {
                    $fail('Enter valid IP addresses or CIDR ranges, for example 203.0.113.10 or 203.0.113.0/24.');
                }
            }],
        ];
    }

    /**
     * A new key needs the plan's developer API and a free key slot. A lapsed account is not refused
     * here: its keys are refused when used (SUBSCRIPTION_INACTIVE).
     */
    private function assertKeyInPlan(): void
    {
        $entitlements = app(EntitlementService::class);
        $businessId = Tenant::idOrFail();
        if (! $entitlements->hasLiveAccess($businessId)) {
            return;
        }
        $entitlements->enforceFeature($businessId, 'developer_api');
        $entitlements->enforceLimit($businessId, 'api_keys_max', 1, "You've reached your plan's limit of {limit} API keys. Revoke one or upgrade.");
    }

    /** Removing restrictions is always possible; adding them needs the plan feature. */
    private function assertAllowListInPlan(array $ips): void
    {
        if ($ips) {
            app(EntitlementService::class)->enforceFeature(Tenant::idOrFail(), 'ip_whitelisting');
        }
    }

    public function revoke(string $id): JsonResponse
    {
        if (! $this->tokens->revoke($id)) {
            return ApiResponse::error('API token not found.', 404);
        }

        return ApiResponse::success(null, 'API token revoked successfully.');
    }

    public function logs(Request $request): JsonResponse
    {
        $request->validate([
            'status_code' => ['nullable', 'integer'],
            'method' => ['nullable', 'string', 'max:10'],
            'endpoint' => ['nullable', 'string', 'max:512'],
            'token_id' => ['nullable', 'uuid'],
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:512'],
        ]);

        $page = $this->logs->paginate($request->query());
        $names = ConnectorApiToken::query()
            ->whereIn('id', collect($page->items())->pluck('connector_api_token_id')->filter()->unique()->values()->all())
            ->pluck('name', 'id');

        return ApiResponse::paginated($page, 'API logs fetched successfully.',
            fn ($log) => $this->logs->sanitize($log) + ['token_name' => $names[$log->connector_api_token_id] ?? null]);
    }

    /** Totals, success rate, latency and status mix of the last ?days= (default 30). */
    public function logStats(Request $request): JsonResponse
    {
        $data = $request->validate(['days' => 'nullable|integer|between:1,90', 'token_id' => 'nullable|uuid']);

        return ApiResponse::success($this->logs->stats((int) ($data['days'] ?? 30), $data['token_id'] ?? null), 'API log stats fetched successfully.');
    }

    public function usage(): JsonResponse
    {
        return ApiResponse::success($this->limits->usageOverview(Tenant::idOrFail()), 'API usage fetched successfully.');
    }

    public function limits(): JsonResponse
    {
        return ApiResponse::success($this->limits->limitsView(Tenant::idOrFail()), 'API limits fetched successfully.');
    }
}
