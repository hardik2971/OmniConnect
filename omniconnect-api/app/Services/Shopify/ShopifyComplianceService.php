<?php

namespace App\Services\Shopify;

use App\Mail\Shopify\ShopifyDataRequestMail;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\ShopifyAbandonedCheckout;
use App\Models\ShopifyConnection;
use App\Models\ShopifyOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Shopify's mandatory compliance (GDPR) webhooks (port of shopify-compliance.service.ts).
 *
 * Customer PII we hold: shopify_orders + shopify_abandoned_checkouts (name/phone/email, keyed by
 * shop_domain so shop/redact still works after app/uninstalled dropped the connection), the
 * contacts the automations created (source "shopify") and the template values sent to them
 * (messages.payload). Merchant configuration (settings, automation templates) is kept.
 * Runs without a tenant: every query is explicitly cross-tenant.
 */
class ShopifyComplianceService
{
    public function __construct(private ShopifyService $shopify) {}

    private function orders(): Builder
    {
        return ShopifyOrder::withoutGlobalScope('business');
    }

    private function checkouts(): Builder
    {
        return ShopifyAbandonedCheckout::withoutGlobalScope('business');
    }

    /** Applies "this customer within this shop" to a query; false when the payload has no identifier. */
    private function customerScope(string $shopDomain, ?array $customer): ?\Closure
    {
        $id = isset($customer['id']) ? trim((string) $customer['id']) : '';
        $email = strtolower(trim((string) ($customer['email'] ?? '')));
        $tail = ShopifyPhone::tail($customer['phone'] ?? null);
        if ($id === '' && $email === '' && ! $tail) {
            return null;
        }

        return function (Builder $q) use ($shopDomain, $id, $email, $tail) {
            $q->where('shop_domain', $shopDomain)->where(function (Builder $w) use ($id, $email, $tail) {
                if ($id !== '') {
                    $w->orWhere('shopify_customer_id', $id);
                }
                if ($email !== '') {
                    $w->orWhereRaw('LOWER(email) = ?', [$email]);
                }
                if ($tail) {
                    $w->orWhere('customer_phone', 'like', '%'.$tail);
                }
            });
        };
    }

    /** Contacts the integration created (source shopify) for these business ids + phones. */
    private function findShopifyContacts(array $businessIds, array $phones)
    {
        $businessIds = array_values(array_unique(array_filter($businessIds)));
        $waIds = array_values(array_unique(array_filter(array_map(fn ($p) => $p ? ShopifyPhone::toWaId($p) : null, $phones))));
        if (! $businessIds || ! $waIds) {
            return collect();
        }

        return collect(array_chunk($waIds, ShopifyConfig::CONTACT_LOOKUP_BATCH))->flatMap(
            fn ($chunk) => Contact::withoutGlobalScope('business')
                ->whereIn('business_id', $businessIds)->whereIn('wa_id', $chunk)->where('source', 'shopify')->get()
        );
    }

    /** Erase contacts' personal data in place (row kept so conversations keep their owner). */
    private function redactContacts($contacts): int
    {
        foreach ($contacts as $contact) {
            $stub = ShopifyConfig::REDACTED_CONTACT_NO_PREFIX.substr(str_replace('-', '', $contact->id), 0, 11);
            $contact->forceFill([
                'name' => ShopifyConfig::REDACTED_CONTACT_NAME,
                'country_code' => '',
                'phone' => $stub,
                'wa_id' => $stub,
                'email' => null,
                'attributes' => null,
                'allow_campaign' => false,
            ])->save();
        }
        $ids = collect($contacts)->pluck('id')->all();
        foreach (array_chunk($ids, ShopifyConfig::CONTACT_LOOKUP_BATCH) as $chunk) {
            $conversationIds = Conversation::withoutGlobalScope('business')->whereIn('contact_id', $chunk)->pluck('id')->all();
            if ($conversationIds) {
                Message::withoutGlobalScope('business')->whereIn('conversation_id', $conversationIds)
                    ->where('type', 'template')->update(['payload' => null]);
            }
        }

        return count($ids);
    }

    // ─── customers/data_request ──────────────────────────────────────────────

    public function handleCustomersDataRequest(array $payload): ?array
    {
        $shopDomain = trim((string) ($payload['shop_domain'] ?? ''));
        $scope = $shopDomain !== '' ? $this->customerScope($shopDomain, $payload['customer'] ?? null) : null;
        $requestId = (string) ($payload['data_request']['id'] ?? '');
        if (! $scope) {
            Log::warning('[Shopify compliance] customers/data_request without a usable identifier', ['shop' => $shopDomain, 'request' => $requestId]);

            return null;
        }

        $orders = $this->orders()->where($scope)->latest()->get();
        $checkouts = $this->checkouts()->where($scope)->latest()->get();
        $contacts = $this->findShopifyContacts(
            [...$orders->pluck('business_id'), ...$checkouts->pluck('business_id'), $this->shopify->businessIdForShop($shopDomain)],
            [...$orders->pluck('customer_phone'), ...$checkouts->pluck('customer_phone'), $payload['customer']['phone'] ?? null],
        );

        $data = [
            'shop_domain' => $shopDomain,
            'requested_at' => now()->toIso8601String(),
            'customer' => [
                'id' => $payload['customer']['id'] ?? null,
                'email' => $payload['customer']['email'] ?? null,
                'phone' => $payload['customer']['phone'] ?? null,
            ],
            'orders' => $orders->map->toArray()->values()->all(),
            'abandoned_checkouts' => $checkouts->map->toArray()->values()->all(),
            'contacts' => $contacts->map->toArray()->values()->all(),
        ];
        Log::info('[Shopify compliance] customers/data_request — export ready', [
            'shop' => $shopDomain, 'request' => $requestId,
            'orders' => count($data['orders']), 'abandoned_checkouts' => count($data['abandoned_checkouts']), 'contacts' => count($data['contacts']),
        ]);

        $this->deliverExport($data, $requestId);

        return $data;
    }

    /** Email the export to the store owner (support inbox when the store's email is unknown). */
    private function deliverExport(array $data, string $requestId): void
    {
        $connection = ShopifyConnection::claimedForShop($data['shop_domain']);
        $to = $connection?->shop_email ?: config('mail.from.address');
        $recordCount = count($data['orders']) + count($data['abandoned_checkouts']) + count($data['contacts']);
        try {
            if (! $to) {
                throw new \RuntimeException('No recipient for the data-request export.');
            }
            Mail::to($to)->send(new ShopifyDataRequestMail(
                shopDomain: $data['shop_domain'],
                dataRequestId: $requestId,
                fileName: 'customer-data-'.(preg_replace('/[^\w-]/', '', $requestId) ?: 'request').'.json',
                exportJson: json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                recordCount: $recordCount,
                businessCode: $connection?->business_id ? \App\Models\Business::query()->whereKey($connection->business_id)->value('business_code') : null,
            ));
        } catch (\Throwable $e) {
            Log::error('[Shopify compliance] customers/data_request — export NOT delivered; resend it from the same payload', [
                'shop' => $data['shop_domain'], 'request' => $requestId, 'error' => $e->getMessage(),
            ]);
        }
    }

    // ─── customers/redact ────────────────────────────────────────────────────

    public function handleCustomersRedact(array $payload): array
    {
        $result = ['orders' => 0, 'abandoned_checkouts' => 0, 'contacts' => 0];
        $shopDomain = trim((string) ($payload['shop_domain'] ?? ''));
        if ($shopDomain === '') {
            return $result;
        }
        $scope = $this->customerScope($shopDomain, $payload['customer'] ?? null);
        $orderIds = array_values(array_filter(array_map('strval', (array) ($payload['orders_to_redact'] ?? []))));
        if (! $scope && ! $orderIds) {
            Log::warning('[Shopify compliance] customers/redact without a usable identifier — ignored', ['shop' => $shopDomain]);

            return $result;
        }

        $orderQuery = fn () => $this->orders()->where(function (Builder $q) use ($scope, $orderIds, $shopDomain) {
            if ($scope) {
                $q->orWhere($scope);
            }
            if ($orderIds) {
                $q->orWhere(fn (Builder $w) => $w->where('shop_domain', $shopDomain)->whereIn('shopify_order_id', $orderIds));
            }
        });

        $orderTraces = $orderQuery()->get(['business_id', 'customer_phone']);
        $checkoutTraces = $scope ? $this->checkouts()->where($scope)->get(['business_id', 'customer_phone']) : collect();

        $result['orders'] = $orderQuery()->delete();
        if ($scope) {
            $result['abandoned_checkouts'] = $this->checkouts()->where($scope)->delete();
        }
        $result['contacts'] = $this->redactContacts($this->findShopifyContacts(
            [...$orderTraces->pluck('business_id'), ...$checkoutTraces->pluck('business_id'), $this->shopify->businessIdForShop($shopDomain)],
            [...$orderTraces->pluck('customer_phone'), ...$checkoutTraces->pluck('customer_phone'), $payload['customer']['phone'] ?? null],
        ));
        Log::info('[Shopify compliance] customers/redact complete', ['shop' => $shopDomain] + $result);

        return $result;
    }

    // ─── shop/redact ─────────────────────────────────────────────────────────

    /** 48h after uninstall: erase everything held for the store. */
    public function handleShopRedact(array $payload): array
    {
        $result = ['orders' => 0, 'abandoned_checkouts' => 0, 'contacts' => 0, 'connections' => 0];
        $shopDomain = trim((string) ($payload['shop_domain'] ?? ''));
        if ($shopDomain === '') {
            return $result;
        }
        $orderTraces = $this->orders()->where('shop_domain', $shopDomain)->get(['business_id', 'customer_phone']);
        $checkoutTraces = $this->checkouts()->where('shop_domain', $shopDomain)->get(['business_id', 'customer_phone']);
        $connected = $this->shopify->businessIdForShop($shopDomain);

        $result['orders'] = $this->orders()->where('shop_domain', $shopDomain)->delete();
        $result['abandoned_checkouts'] = $this->checkouts()->where('shop_domain', $shopDomain)->delete();
        $result['contacts'] = $this->redactContacts($this->findShopifyContacts(
            [...$orderTraces->pluck('business_id'), ...$checkoutTraces->pluck('business_id'), $connected],
            [...$orderTraces->pluck('customer_phone'), ...$checkoutTraces->pluck('customer_phone')],
        ));
        $result['connections'] = ShopifyConnection::withoutGlobalScope('business')->where('shop_domain', $shopDomain)->delete();
        Log::info('[Shopify compliance] shop/redact complete', ['shop' => $shopDomain] + $result);

        return $result;
    }
}
