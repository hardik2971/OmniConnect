<?php

namespace App\Services\Shopify;

use App\Models\DiscountCode;
use Illuminate\Support\Facades\Log;

/**
 * Copies our discount codes into the connected Shopify store as basic code discounts
 * (discountCodeBasicCreate, needs write_discounts), mirroring the WooCommerce coupons.
 * A store problem is kept on the code (shopify_error), never thrown — except on delete, where
 * removing the code only here would leave a working code in the store.
 */
class ShopifyDiscountService
{
    public const RECONNECT = 'Reconnect your Shopify store once and allow managing discounts to copy codes there.';

    private const CREATE = <<<'GQL'
        mutation DiscountCreate($basicCodeDiscount: DiscountCodeBasicInput!) {
          discountCodeBasicCreate(basicCodeDiscount: $basicCodeDiscount) {
            codeDiscountNode { id }
            userErrors { field message }
          }
        }
        GQL;

    private const ACTIVATE = <<<'GQL'
        mutation DiscountActivate($id: ID!) { discountCodeActivate(id: $id) { codeDiscountNode { id } userErrors { field message } } }
        GQL;

    private const DEACTIVATE = <<<'GQL'
        mutation DiscountDeactivate($id: ID!) { discountCodeDeactivate(id: $id) { codeDiscountNode { id } userErrors { field message } } }
        GQL;

    private const DELETE = <<<'GQL'
        mutation DiscountDelete($id: ID!) { discountCodeDelete(id: $id) { deletedCodeDiscountId userErrors { field message } } }
        GQL;

    public function __construct(private ShopifyService $shopify) {}

    /** Create the code in the store, or bring its on/off state in line. */
    public function push(DiscountCode $code): void
    {
        $c = $this->shopify->connectionFor((string) $code->business_id);
        if (! $c) {
            return;
        }
        if (! ShopifyConfig::allows($c->scope, 'discounts')) {
            $code->update(['shopify_error' => self::RECONNECT]);

            return;
        }
        if ($code->type === DiscountCode::FIXED && $c->currency && $code->currency && strtoupper($code->currency) !== strtoupper($c->currency)) {
            $code->update(['shopify_error' => "Your Shopify store sells in {$c->currency}, so this {$code->currency} code is not copied there."]);

            return;
        }
        try {
            $token = $this->shopify->getAccessToken($c->business_id);
            if ($code->shopify_discount_id) {
                $this->mutate($c->shop_domain, $token, $code->is_active ? self::ACTIVATE : self::DEACTIVATE, ['id' => $code->shopify_discount_id],
                    $code->is_active ? 'discountCodeActivate' : 'discountCodeDeactivate');
                $code->update(['shopify_error' => null]);

                return;
            }
            $data = $this->mutate($c->shop_domain, $token, self::CREATE, ['basicCodeDiscount' => $this->input($code)], 'discountCodeBasicCreate');
            $id = $data['codeDiscountNode']['id'] ?? null;
            $code->update(['shopify_discount_id' => $id, 'shopify_error' => null]);
            // Shopify has no "create switched off": a code made while off is switched off right after.
            if ($id && ! $code->is_active) {
                $this->mutate($c->shop_domain, $token, self::DEACTIVATE, ['id' => $id], 'discountCodeDeactivate');
            }
        } catch (ShopifyException $e) {
            $code->update(['shopify_error' => mb_substr($e->status === 409 ? $e->getMessage() : 'Not in your Shopify store: '.$e->getMessage(), 0, 500)]);
        }
    }

    public function delete(DiscountCode $code): void
    {
        if (! $code->shopify_discount_id || ! $c = $this->shopify->connectionFor((string) $code->business_id)) {
            return;
        }
        try {
            $this->mutate($c->shop_domain, $this->shopify->getAccessToken($c->business_id), self::DELETE, ['id' => $code->shopify_discount_id], 'discountCodeDelete');
        } catch (ShopifyException $e) {
            if (! preg_match('/not exist|not found|could not be found/i', $e->getMessage())) {
                throw $e;
            }
        }
    }

    /** DiscountCodeBasicInput for API 2025-07 (`context` replaces the older customerSelection). */
    public function input(DiscountCode $code): array
    {
        $value = $code->type === DiscountCode::PERCENT
            ? ['percentage' => round((float) $code->value / 100, 4)]
            : ['discountAmount' => ['amount' => (string) $code->value, 'appliesOnEachItem' => false]];

        return [
            'title' => $code->code,
            'code' => $code->code,
            'startsAt' => ($code->created_at ?? now())->copy()->utc()->toIso8601String(),
            'endsAt' => $code->expires_at?->copy()->utc()->toIso8601String(),
            'context' => ['all' => 'ALL'],
            'customerGets' => ['value' => $value, 'items' => ['all' => true]],
            'minimumRequirement' => $code->min_order_amount !== null && (float) $code->min_order_amount > 0
                ? ['subtotal' => ['greaterThanOrEqualToSubtotal' => (string) $code->min_order_amount]]
                : null,
            'usageLimit' => $code->max_uses,
            'appliesOncePerCustomer' => (bool) $code->once_per_customer,
        ];
    }

    /** Run a mutation and return its payload; access, user and transport errors become ShopifyException. */
    private function mutate(string $shop, string $token, string $query, array $variables, string $field): array
    {
        $json = $this->shopify->graphql($shop, $token, $query, $variables);
        $top = $json['errors'] ?? [];
        if (collect($top)->contains(fn ($e) => ($e['extensions']['code'] ?? null) === 'ACCESS_DENIED')) {
            throw new ShopifyException(self::RECONNECT, 409);
        }
        $payload = $json['data'][$field] ?? null;
        $errors = $payload['userErrors'] ?? [];
        if ($payload === null || $errors) {
            $message = $errors[0]['message'] ?? ($top[0]['message'] ?? 'Shopify did not answer.');
            Log::info('[Shopify] discount mutation refused', ['field' => $field, 'error' => $message]);
            throw new ShopifyException($message, 422);
        }

        return $payload;
    }
}
