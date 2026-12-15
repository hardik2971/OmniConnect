<?php

namespace App\Http\Controllers\Api\V1\Settings;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Services\Crm\PipelineService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use App\Support\Timezones;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** /settings/workspace: name, size, category, timezone and the currency deals are valued in. */
class WorkspaceController extends Controller
{
    public const TEAM_SIZES = ['1', '2-10', '11-50', '51-200', '201-500', '500+'];

    public const CATEGORIES = ['technology', 'marketing', 'ecommerce', 'real_estate', 'healthcare', 'finance', 'education', 'other'];

    public const CURRENCIES = ['INR', 'USD', 'EUR', 'GBP', 'AED', 'AUD', 'BRL', 'CAD', 'SAR', 'SGD', 'ZAR'];

    public function show(): JsonResponse
    {
        return ApiResponse::success($this->format($this->business()));
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'team_size' => ['sometimes', 'nullable', Rule::in(self::TEAM_SIZES)],
            'business_category' => ['sometimes', 'nullable', Rule::in(self::CATEGORIES)],
            'crm_currency' => ['sometimes', 'required', Rule::in(self::CURRENCIES)],
            'timezone' => ['sometimes', 'required', 'string', 'max:64', fn ($a, $v, $fail) => Timezones::normalize((string) $v) ?: $fail('Choose a valid timezone.')],
        ]);
        if (isset($data['timezone'])) {
            $data['timezone'] = Timezones::normalize($data['timezone']);
        }
        $business = $this->business();
        $business->update($data);

        return ApiResponse::success($this->format($business), 'Workspace updated');
    }

    private function business(): Business
    {
        return Business::findOrFail(Tenant::idOrFail());
    }

    private function format(Business $b): array
    {
        return $b->only(['id', 'name', 'business_code', 'team_size', 'business_category', 'timezone']) + [
            'crm_currency' => $b->crm_currency ?: PipelineService::DEFAULT_CURRENCY,
        ];
    }
}
