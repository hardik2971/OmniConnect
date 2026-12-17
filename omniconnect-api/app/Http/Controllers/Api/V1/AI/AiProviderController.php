<?php

namespace App\Http\Controllers\Api\V1\AI;

use App\Http\Controllers\Controller;
use App\Services\AI\AiProviderCatalog;
use App\Services\AI\AiProviderService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** /ai-providers — the workspace's own AI keys, default provider/model and token usage (administrators). */
class AiProviderController extends Controller
{
    public function __construct(private AiProviderService $providers) {}

    public function index(): JsonResponse
    {
        return ApiResponse::success($this->providers->overview());
    }

    public function save(Request $request, string $provider): JsonResponse
    {
        $data = $request->validate([
            'api_key' => ['sometimes', 'nullable', 'string', 'min:8', 'max:500'],
            'default_model' => ['sometimes', 'nullable', 'string', 'max:191'],
            'is_enabled' => ['sometimes', 'nullable', 'boolean'],
        ]);

        return ApiResponse::success($this->providers->save($provider, $data), 'AI provider saved');
    }

    public function test(string $provider): JsonResponse
    {
        $result = $this->providers->test($provider);

        return ApiResponse::success($result, $result['message']);
    }

    public function models(Request $request, string $provider): JsonResponse
    {
        return ApiResponse::success($this->providers->models($provider, $request->boolean('refresh')));
    }

    public function destroy(string $provider): JsonResponse
    {
        $this->providers->disconnect($provider);

        return ApiResponse::success(null, 'AI provider disconnected');
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $features = array_keys(AiProviderCatalog::FEATURES);
        $providers = array_keys(AiProviderCatalog::PROVIDERS);
        $data = $request->validate([
            'default_provider' => ['sometimes', 'nullable', Rule::in($providers)],
            'feature_overrides' => ['sometimes', 'nullable', 'array'],
            'feature_overrides.*' => ['nullable', 'array'],
            'feature_overrides.*.provider' => ['nullable', Rule::in($providers)],
            'feature_overrides.*.model' => ['nullable', 'string', 'max:191'],
        ]);
        $unknown = array_diff(array_keys((array) ($data['feature_overrides'] ?? [])), $features);
        if ($unknown) {
            return ApiResponse::error('Unknown AI feature: '.implode(', ', $unknown), 422);
        }

        return ApiResponse::success($this->providers->updateSettings($data), 'AI settings saved');
    }

    public function usage(Request $request): JsonResponse
    {
        $data = $request->validate(['month' => ['nullable', 'date_format:Y-m']]);

        return ApiResponse::success($this->providers->usage($data['month'] ?? null));
    }
}
