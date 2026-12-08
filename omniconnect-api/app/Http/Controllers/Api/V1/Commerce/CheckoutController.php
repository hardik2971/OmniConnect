<?php

namespace App\Http\Controllers\Api\V1\Commerce;

use App\Http\Controllers\Controller;
use App\Services\Commerce\CatalogCheckoutService;
use App\Services\Commerce\CheckoutSettingsService;
use App\Services\Commerce\CommerceConstants;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Commerce → Checkout settings + the delivery-address WhatsApp Flow. */
class CheckoutController extends Controller
{
    public function __construct(private CheckoutSettingsService $settings, private CatalogCheckoutService $checkout) {}

    public function show(): JsonResponse
    {
        return ApiResponse::success($this->settings->get(), 'Checkout settings fetched.');
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'online_enabled' => ['sometimes', 'boolean'],
            'cod_enabled' => ['sometimes', 'boolean'],
            'auto_send_payment_link' => ['sometimes', 'boolean'],
            'collect_address' => ['sometimes', 'boolean'],
            'cod_confirmation_required' => ['sometimes', 'boolean'],
            'address_capture_method' => ['sometimes', Rule::in(CommerceConstants::ADDRESS_METHODS)],
            'address_flow_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'address_bot_flow_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'cod_max_amount' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'payment_link_expiry_hours' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:4320'],
            'online_collection_method' => ['sometimes', Rule::in(CommerceConstants::COLLECTION_METHODS)],
            'online_payment_provider' => ['sometimes', Rule::in(CommerceConstants::PROVIDERS)],
        ]);
        foreach (['online_enabled', 'cod_enabled', 'auto_send_payment_link', 'collect_address', 'cod_confirmation_required'] as $k) {
            if (array_key_exists($k, $data)) {
                $data[$k] = (bool) $data[$k];
            }
        }

        return ApiResponse::success($this->settings->update($data), 'Checkout settings updated.');
    }

    public function addressFlow(): JsonResponse
    {
        return ApiResponse::success($this->checkout->addressFlowStatus(), 'Address form status fetched.');
    }

    public function provisionAddressFlow(Request $request): JsonResponse
    {
        // Publishing a WhatsApp Flow is a paid feature (same gate as Automations → Flows).
        $entitlements = 'App\\Services\\Subscriptions\\EntitlementService';
        if (class_exists($entitlements)) {
            $check = app($entitlements)->check(Tenant::idOrFail(), 'whatsapp_flows');
            if (! ($check['allowed'] ?? true)) {
                return ApiResponse::error(
                    'Form-based address capture uses WhatsApp Flows — upgrade your plan to enable it. Your current plan collects the address with a text prompt instead.',
                    403,
                    ['code' => 'PLAN_UPGRADE_REQUIRED', 'feature' => 'whatsapp_flows']
                );
            }
        }
        $result = $this->checkout->provisionAddressFlow($request->attributes->get('business'));
        if (! $result['published']) {
            return ApiResponse::error("WhatsApp couldn't publish the address form (".($result['error'] ?? 'unknown error').'). This usually needs a verified business and a live number. Until then, address capture falls back to a text prompt.', 400);
        }

        return ApiResponse::success(['published' => true], 'Address form created and published.');
    }
}
