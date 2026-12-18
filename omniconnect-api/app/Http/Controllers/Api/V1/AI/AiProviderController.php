<?php

namespace App\Http\Controllers\Api\V1\AI;

use App\Http\Controllers\Controller;
use App\Models\AiProviderKey;
use App\Services\AI\AiProviderCatalog;
use App\Services\AI\AiProviderService;
use App\Services\AI\AiSpendLimits;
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

    /** Safeguards & limits: the caps on the own keys and this month's use against them. */
    public function limits(AiSpendLimits $limits): JsonResponse
    {
        return ApiResponse::success($limits->status());
    }

    public function updateLimits(Request $request, AiSpendLimits $limits): JsonResponse
    {
        $providers = array_keys(AiProviderCatalog::PROVIDERS);
        $data = $request->validate([
            'warn_percent' => ['sometimes', 'nullable', 'integer', 'min:10', 'max:99'],
            'overall' => ['sometimes', 'nullable', 'array'],
            'overall.max_tokens' => ['nullable', 'integer', 'min:1', 'max:1000000000000'],
            'overall.max_cost' => ['nullable', 'numeric', 'min:0.01', 'max:10000000'],
            'providers' => ['sometimes', 'nullable', 'array'],
            'providers.*' => ['nullable', 'array'],
            'providers.*.max_tokens' => ['nullable', 'integer', 'min:1', 'max:1000000000000'],
            'providers.*.max_cost' => ['nullable', 'numeric', 'min:0.01', 'max:10000000'],
            'providers.*.input_price' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'providers.*.output_price' => ['nullable', 'numeric', 'min:0', 'max:100000'],
        ]);
        $unknown = array_diff(array_keys((array) ($data['providers'] ?? [])), $providers);
        if ($unknown) {
            return ApiResponse::error('Unknown AI provider: '.implode(', ', $unknown), 422);
        }

        return ApiResponse::success($limits->save($data, AiProviderKey::query()->pluck('provider')->all()), 'Limits saved');
    }

    public function usage(Request $request): JsonResponse
    {
        $data = $request->validate(['month' => ['nullable', 'date_format:Y-m']]);

        return ApiResponse::success($this->providers->usage($data['month'] ?? null));
    }
}
