<?php

namespace App\Services\Billing;

use App\Models\BillingDetail;
use App\Models\Business;
use App\Models\User;
use App\Services\Subscriptions\ShopifyBillingService;
use App\Services\Subscriptions\SubscriptionService;
use App\Support\Tenant;

/** Billing details (port of billing.service). The billing contact is the business owner. */
class BillingService
{
    public function __construct(private readonly SubscriptionService $subscriptions) {}

    public static function rules(): array
    {
        return [
            'company_name' => ['required', 'string', 'min:1', 'max:255'],
            // Invoices are emailed here when set (otherwise to the account owner).
            'billing_email' => ['nullable', 'email', 'max:255'],
            'billing_phone' => ['nullable', 'string', 'max:32', 'regex:/^\+?[0-9][0-9 ()\-]{5,31}$/'],
            'address_line1' => ['required', 'string', 'max:500'],
            'address_line2' => ['nullable', 'string', 'max:500'],
            'address_line3' => ['nullable', 'string', 'max:500'],
            'city' => ['required', 'string', 'max:100'],
            'zip' => ['required', 'string', 'max:20'],
            'state' => ['required', 'string', 'max:100'],
            'country' => ['required', 'string', 'max:100'],
            // GSTIN only exists in India — required there, optional elsewhere.
            'tax_id' => ['nullable', 'string', 'max:100', 'required_if:country,India,india,INDIA'],
        ];
    }

    public function details(string $businessId): array
    {
        $business = Business::query()->find($businessId);
        $owner = $business?->owner_user_id ? User::query()->find($business->owner_user_id) : null;
        $detail = BillingDetail::withoutGlobalScope('business')->where('business_id', $businessId)->first();
        $viaShopify = $this->billsThroughShopify($businessId);

        return [
            'billing_info' => $detail,
            'contact' => [
                'name' => $owner?->name,
                'email' => $owner?->email ?? $business?->email,
                'phone_number' => $owner?->phone_number ?? $business?->phone,
            ],
            'checkout_provider' => $viaShopify ? 'shopify' : $this->subscriptions->providerFor(
                $detail?->country, $business?->phone_number, $owner?->country_code ?? null
            ),
            'checkout_currency' => $viaShopify ? $this->shopifyCurrency($businessId) : null,
        ];
    }

    public function save(string $businessId, array $data): BillingDetail
    {
        return Tenant::run($businessId, function () use ($businessId, $data) {
            $detail = BillingDetail::query()->firstOrNew(['business_id' => $businessId]);
            $detail->business_id = $businessId;
            $detail->fill([
                'company_name' => $data['company_name'],
                'billing_email' => isset($data['billing_email']) ? mb_strtolower(trim($data['billing_email'])) : null,
                'billing_phone' => isset($data['billing_phone']) ? trim($data['billing_phone']) : null,
                'address_line1' => $data['address_line1'],
                'address_line2' => $data['address_line2'] ?? null,
                'address_line3' => $data['address_line3'] ?? null,
                'city' => $data['city'],
                'zip' => $data['zip'],
                'state' => $data['state'],
                'country' => $data['country'],
                'tax_id' => $data['tax_id'] ?? null,
            ])->save();

            return $detail->fresh();
        });
    }

    private function billsThroughShopify(string $businessId): bool
    {
        $class = ShopifyBillingService::connectionClass();
        if (! $class || ! config('services.shopify.api_key')) {
            return false;
        }

        return $class::withoutGlobalScope('business')->where('business_id', $businessId)->exists();
    }

    private function shopifyCurrency(string $businessId): string
    {
        $class = ShopifyBillingService::connectionClass();
        try {
            $currency = $class ? $class::withoutGlobalScope('business')->where('business_id', $businessId)->value('billing_currency') : null;
        } catch (\Throwable) {
            $currency = null; // column not present on the connector's table
        }

        return $currency === 'INR' ? 'INR' : 'USD';
    }
}
