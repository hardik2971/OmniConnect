<?php

namespace App\Http\Controllers\Api\V1\Connectors;

use App\Http\Controllers\Controller;
use App\Services\Connectors\ConnectorApiLimitService;
use App\Services\Connectors\ConnectorApiLogService;
use App\Services\Connectors\ConnectorScopes;
use App\Services\Connectors\ConnectorTokenService;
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

    public function tokens(): JsonResponse
    {
        return ApiResponse::success($this->tokens->list(), 'API tokens fetched successfully.');
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', 'regex:/\S/'],
            'scopes' => ['required', 'array', 'min:1'],
            'scopes.*' => ['string', Rule::in(ConnectorScopes::all())],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ]);

        $created = $this->tokens->create($data['name'], $data['scopes'], $data['expires_at'] ?? null, $request->user()?->id);

        return ApiResponse::created($created, 'API token created successfully. Copy it now — it will not be shown again.');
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
        ]);

        return ApiResponse::paginated($this->logs->paginate($request->query()), 'API logs fetched successfully.',
            fn ($log) => $this->logs->sanitize($log));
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
