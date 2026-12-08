<?php

namespace App\Http\Controllers\Api\V1\Commerce;

use App\Http\Controllers\Controller;
use App\Services\Commerce\CatalogAutomationService;
use App\Services\Commerce\CommerceConstants;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Commerce → Order automations (catalog-order notifications). */
class OrderAutomationController extends Controller
{
    public function __construct(private CatalogAutomationService $automation) {}

    public function settings(): JsonResponse
    {
        return ApiResponse::success($this->automation->settings(), 'Order automation settings fetched.');
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $rules = [];
        foreach (array_keys(CommerceConstants::DEFAULT_CATALOG_SETTINGS) as $key) {
            $rules[$key] = ['sometimes', 'boolean'];
        }
        $data = $request->validate($rules);
        $data = array_map(fn ($v) => (bool) $v, $data);

        return ApiResponse::success($this->automation->updateSettings($data), 'Order automation settings updated.');
    }

    public function templates(): JsonResponse
    {
        return ApiResponse::success(['templates' => $this->automation->templatesStatus()], 'Order automation templates fetched.');
    }

    public function provisionTemplates(Request $request): JsonResponse
    {
        $business = $request->attributes->get('business');
        if (! $business?->isChannelConnected()) {
            return ApiResponse::error('Connect a WhatsApp number first.', 409);
        }

        return ApiResponse::success(
            ['templates' => $this->automation->provisionTemplates($business)],
            'Order automation templates created and submitted for approval.'
        );
    }

    public function automationTemplates(): JsonResponse
    {
        return ApiResponse::success(['templates' => $this->automation->automationTemplates(), 'variables' => CommerceConstants::VARIABLES], 'Order automation config fetched.');
    }

    public function updateAutomationTemplates(Request $request): JsonResponse
    {
        $data = $request->validate([
            'templates' => ['present', 'array'],
            'templates.*.event_key' => ['required', 'string'],
            'templates.*.mode' => ['nullable', 'in:default,custom'],
            'templates.*.template_name' => ['nullable', 'string', 'max:255'],
            'templates.*.variable_mapping' => ['nullable', 'array'],
        ]);

        return ApiResponse::success(['templates' => $this->automation->upsertAutomationTemplates($data['templates'])], 'Order automation config updated.');
    }
}
