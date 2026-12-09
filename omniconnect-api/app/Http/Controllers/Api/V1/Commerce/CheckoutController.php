<?php

namespace App\Http\Controllers\Api\V1\Commerce;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Product;
use App\Services\Payments\QrPoster;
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
            'currency' => ['sometimes', 'string', Rule::in(CommerceConstants::CURRENCIES)],
        ]);
        foreach (['online_enabled', 'cod_enabled', 'auto_send_payment_link', 'collect_address', 'cod_confirmation_required'] as $k) {
            if (array_key_exists($k, $data)) {
                $data[$k] = (bool) $data[$k];
            }
        }

        return ApiResponse::success($this->settings->update($data), 'Checkout settings updated.');
    }

    /**
     * GET /checkout/storefront — the business's WhatsApp storefront: the wa.me chat link, the
     * catalog link (wa.me/c/…) when a Meta catalog is connected, a QR code for it and share text.
     */
    public function storefront(): JsonResponse
    {
        $business = Business::find(Tenant::idOrFail());
        $digits = preg_replace('/\D+/', '', (string) $business?->phone_number);
        $catalogConnected = (bool) $business?->catalog_id;
        $chatLink = $digits ? 'https://wa.me/'.$digits : null;
        $catalogLink = $digits && $catalogConnected ? 'https://wa.me/c/'.$digits : null;
        $shareLink = $catalogLink ?? $chatLink;
        $name = $business?->display_name ?: $business?->name;

        return ApiResponse::success([
            'phone_number' => $digits ?: null,
            'display_name' => $name,
            'channel_connected' => (bool) $business?->isChannelConnected(),
            'catalog_connected' => $catalogConnected,
            'catalog_id' => $business?->catalog_id,
            'catalog_name' => $business?->catalog_name,
            'chat_link' => $chatLink,
            'catalog_link' => $catalogLink,
            'share_link' => $shareLink,
            'share_text' => $shareLink ? ($catalogLink
                ? "Browse {$name}'s catalog and order on WhatsApp: {$shareLink}"
                : "Chat with {$name} on WhatsApp: {$shareLink}") : null,
            'qr_svg' => $shareLink ? 'data:image/svg+xml;base64,'.base64_encode(QrPoster::qrSvg($shareLink, 8)) : null,
            'products_count' => Product::query()->count(),
            'active_products_count' => Product::query()->where('is_active', true)->count(),
            'currency' => $this->settings->storeCurrency(),
        ], 'Storefront fetched.');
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
