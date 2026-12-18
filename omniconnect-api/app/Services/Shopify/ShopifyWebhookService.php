<?php

namespace App\Services\Shopify;

use App\Models\ShopifyConnection;
use App\Models\ShopifyOrder;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;

/**
 * Shopify webhook receiver logic (port of shopify-webhook.service.ts): stores orders and
 * checkouts and sends the WhatsApp automations. Every one-time notification is claimed
 * atomically through its *_sent_at stamp, so racing / redelivered events never double-send.
 */
class ShopifyWebhookService
{
    public function __construct(
        private ShopifyService $shopify,
        private ShopifySettingsService $settings,
        private ShopifyAutomationService $automation,
        private ShopifyMessageService $messages,
        private ShopifyAbandonedCartService $carts,
        private ShopifyAddonService $addon,
    ) {}

    /** base64(HMAC-SHA256(rawBody, app secret)); fails closed when the secret is unset. */
    public static function verifyHmac(?string $rawBody, ?string $hmacHeader): bool
    {
        $secret = ShopifyConfig::apiSecret();
        if ($rawBody === null || $rawBody === '' || ! $hmacHeader || ! $secret) {
            return false;
        }

        return hash_equals(base64_encode(hash_hmac('sha256', $rawBody, $secret, true)), $hmacHeader);
    }

    // ─── Router ──────────────────────────────────────────────────────────────

    public function process(string $topic, string $shopDomain, array $body, ?\DateTimeInterface $triggeredAt = null): void
    {
        Log::info('[Shopify webhook] received', ['topic' => $topic, 'shop' => $shopDomain]);

        if ($topic === 'app/uninstalled') {
            $this->handleAppUninstalled($shopDomain, $triggeredAt);

            return;
        }
        if ($topic === 'app_subscriptions/update') {
            if (! $this->addon->handleWebhook($body)) {
                $this->syncPlanCharge($body);
            }

            return;
        }

        $businessId = $this->shopify->businessIdForShop($shopDomain);
        if (! $businessId) {
            Log::warning('[Shopify webhook] no connection for shop — ignoring', ['shop' => $shopDomain, 'topic' => $topic]);

            return;
        }

        Tenant::run($businessId, function () use ($topic, $businessId, $shopDomain, $body) {
            match ($topic) {
                'orders/create' => $this->handleOrderCreate($businessId, $shopDomain, $body),
                'orders/updated' => $this->handleOrderUpdated($businessId, $shopDomain, $body),
                'orders/paid' => $this->handleOrderPaid($businessId, $shopDomain, $body),
                'orders/fulfilled' => $this->handleOrderFulfilled($businessId, $shopDomain, $body),
                'fulfillments/create' => $this->handleFulfillmentCreate($businessId, $body),
                'fulfillments/update' => $this->handleFulfillmentUpdate($businessId, $body),
                'fulfillment_orders/placed_on_hold' => $this->sendOrderStatusNotification(
                    $businessId,
                    $this->resolveFulfillmentOrderOrderId($businessId, $shopDomain, $body),
                    'order_on_hold',
                    'on_hold_sent_at'
                ),
                'checkouts/create', 'checkouts/update' => $this->carts->handleCheckoutUpsert($businessId, $shopDomain, $body),
                default => Log::info('[Shopify webhook] unhandled topic', ['topic' => $topic]),
            };
        });
    }

    /**
     * A plan charge (subscriptions module): re-read it through the module's Shopify billing
     * service when that module is installed. Best-effort — the module also syncs on read.
     */
    private function syncPlanCharge(array $body): void
    {
        $chargeId = $body['app_subscription']['admin_graphql_api_id'] ?? null;
        $model = 'App\\Models\\Subscription';
        $billing = 'App\\Services\\Subscriptions\\ShopifyBillingService';
        if (! $chargeId || ! class_exists($model) || ! class_exists($billing) || ! method_exists($billing, 'sync')) {
            return;
        }
        try {
            $subscription = $model::withoutGlobalScope('business')->where('shopify_subscription_id', $chargeId)->first();
            if ($subscription) {
                Tenant::run($subscription->business_id, fn () => app($billing)->sync($subscription));
            }
        } catch (\Throwable $e) {
            Log::warning('[Shopify webhook] plan charge sync failed', ['charge' => $chargeId, 'error' => $e->getMessage()]);
        }
    }

    // ─── Field helpers ───────────────────────────────────────────────────────

    private function pickName(array $order): string
    {
        return ShopifyAbandonedCartService::addressName($order['billing_address'] ?? null)
            ?: ShopifyAbandonedCartService::addressName($order['shipping_address'] ?? null)
            ?: ShopifyAbandonedCartService::joinName($order['customer']['first_name'] ?? null, $order['customer']['last_name'] ?? null)
            ?: 'Customer';
    }

    private function orderLabel(array $order): string
    {
        $name = trim((string) ($order['name'] ?? ''));
        if ($name !== '') {
            return $name;
        }

        return isset($order['order_number']) ? '#'.$order['order_number'] : '#'.($order['id'] ?? '');
    }

    private function trackingFromOrder(array $order): ?array
    {
        $f = $order['fulfillments'][0] ?? null;
        if (! $f) {
            return null;
        }

        return ['number' => $f['tracking_number'] ?? null, 'url' => $f['tracking_url'] ?? null, 'company' => $f['tracking_company'] ?? null];
    }

    private function isCodOrder(array $order): bool
    {
        $gateways = array_filter(array_merge([$order['gateway'] ?? null], (array) ($order['payment_gateway_names'] ?? [])));
        foreach ($gateways as $g) {
            if (is_string($g) && preg_match(ShopifyConfig::COD_GATEWAY_RE, $g)) {
                return true;
            }
        }

        return false;
    }

    private static function formatTotal(?string $currency, mixed $total): string
    {
        return trim(implode(' ', array_filter([trim((string) $currency), trim((string) $total)], fn ($s) => $s !== '')));
    }

    private function buildOrderContext(ShopifyOrder $row, string $name, ?array $tracking): array
    {
        return [
            'customer_name' => $name,
            'order_number' => $row->order_number ?: '#'.$row->shopify_order_id,
            'order_total' => self::formatTotal($row->currency, $row->total_price),
            'currency' => (string) $row->currency,
            'tracking_number' => (string) ($tracking['number'] ?? ''),
            'tracking_url' => (string) (($tracking['url'] ?? null) ?: $row->order_status_url),
            'order_status_url' => (string) $row->order_status_url,
            'payment_url' => (string) $row->order_status_url,
            'recovery_url' => '',
        ];
    }

    // ─── Persistence ─────────────────────────────────────────────────────────

    /** Totals, addresses, note and tags of an order payload (REST shape), for the order detail view. */
    private static function orderDetails(array $order): array
    {
        $money = fn ($v) => is_numeric($v) ? (string) $v : null;
        $address = fn ($a) => is_array($a) ? array_intersect_key($a, array_flip([
            'name', 'first_name', 'last_name', 'company', 'address1', 'address2', 'city', 'province', 'zip', 'country', 'country_code', 'phone',
        ])) : null;
        $tags = $order['tags'] ?? [];

        return [
            'subtotal_price' => $money($order['subtotal_price'] ?? null),
            'total_tax' => $money($order['total_tax'] ?? null),
            'total_discounts' => $money($order['total_discounts'] ?? null),
            'total_shipping' => $money($order['total_shipping_price_set']['shop_money']['amount'] ?? ($order['total_shipping'] ?? null)),
            'shipping_address' => $address($order['shipping_address'] ?? null),
            'billing_address' => $address($order['billing_address'] ?? null),
            'note' => is_string($order['note'] ?? null) ? mb_substr($order['note'], 0, 2000) : null,
            'tags' => array_values(array_filter(array_map('trim', is_array($tags) ? $tags : explode(',', (string) $tags)))),
            'cancel_reason' => $order['cancel_reason'] ?? null,
        ];
    }

    private static function parseTime(mixed $value): ?CarbonImmutable
    {
        try {
            return is_string($value) && $value !== '' ? CarbonImmutable::parse($value)->utc() : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Store (or refresh) an order from a REST-shaped payload. Used by the webhooks and by the import
     * of past orders (ShopifyOrderService). Sends nothing.
     */
    public function upsertOrder(string $shopDomain, array $order): ?ShopifyOrder
    {
        $shopifyOrderId = isset($order['id']) ? (string) $order['id'] : '';
        if ($shopifyOrderId === '') {
            Log::warning('[Shopify webhook] order without id — skipping', ['shop' => $shopDomain]);

            return null;
        }
        $values = [
            'shop_domain' => $shopDomain,
            'order_number' => mb_substr($this->orderLabel($order), 0, 32),
            'customer_name' => $this->pickName($order),
            'customer_phone' => ShopifyPhone::resolveCustomerPhone($order),
            'details' => self::orderDetails($order),
        ];
        // Only the fields the payload carries: the import of past orders (GraphQL) has no checkout
        // token, and must not wipe what a webhook stored before.
        $has = fn (string $key) => array_key_exists($key, $order);
        foreach (['email', 'currency', 'financial_status', 'fulfillment_status', 'checkout_token', 'order_status_url'] as $key) {
            if ($has($key)) {
                $values[$key] = $order[$key];
            }
        }
        if ($has('total_price')) {
            $values['total_price'] = is_numeric($order['total_price']) ? $order['total_price'] : null;
        }
        if ($has('gateway') || $has('payment_gateway_names')) {
            $values['payment_gateway'] = $order['gateway'] ?? ($order['payment_gateway_names'][0] ?? null);
        }
        if ($has('line_items')) {
            $values['line_items'] = array_map(fn ($li) => [
                'title' => $li['title'] ?? $li['name'] ?? null,
                'quantity' => $li['quantity'] ?? 1,
                'price' => $li['price'] ?? null,
            ] + array_filter([
                'sku' => $li['sku'] ?? null,
                'variant_title' => $li['variant_title'] ?? null,
                'image_url' => $li['image_url'] ?? null,
            ], fn ($v) => $v !== null && $v !== ''), (array) $order['line_items']);
        }
        if ($has('cancelled_at')) {
            $values['cancelled_at'] = self::parseTime($order['cancelled_at']);
        }
        if ($placed = self::parseTime($order['created_at'] ?? null)) {
            $values['ordered_at'] = $placed;
        }
        if (isset($order['customer']['id'])) {
            $values['shopify_customer_id'] = (string) $order['customer']['id'];
        }
        if ($tracking = $this->trackingFromOrder($order)) {
            $values['tracking'] = $tracking;
        }

        $existing = ShopifyOrder::query()->where('shopify_order_id', $shopifyOrderId)->first();
        if ($existing) {
            $existing->update($values);

            return $existing;
        }
        try {
            return ShopifyOrder::create($values + ['shopify_order_id' => $shopifyOrderId, 'line_items' => []]);
        } catch (UniqueConstraintViolationException) {
            // orders/create and orders/paid raced — update the row the sibling inserted.
            $raced = ShopifyOrder::query()->where('shopify_order_id', $shopifyOrderId)->firstOrFail();
            $raced->update($values);

            return $raced;
        }
    }

    /** Atomically flip a *_sent_at stamp null → now; true only for the winner. */
    private function claimSend(string $rowId, string $field): bool
    {
        return ShopifyOrder::query()->where('id', $rowId)->whereNull($field)->update([$field => now()]) > 0;
    }

    private function releaseClaim(string $rowId, string $field): void
    {
        ShopifyOrder::query()->where('id', $rowId)->update([$field => null]);
    }

    private function automationsAllowed(string $businessId, string $orderId, string $event): bool
    {
        if ($this->addon->hasAutomationsAccess($businessId)) {
            return true;
        }
        Log::info('[Shopify webhook] Shopify automations not active — notification skipped', ['order' => $orderId, 'event' => $event]);

        return false;
    }

    /** Resolve + send an automation for an already-claimed stamp; release the claim on failure. */
    private function deliver(ShopifyOrder $row, string $eventKey, string $field, ?array $tracking, array $buttons = []): bool
    {
        $name = $this->messages->resolveDisplayName($row->customer_phone, $row->customer_name);
        $ctx = $this->buildOrderContext($row, $name, $tracking);
        $send = $this->automation->resolveSend($eventKey, $ctx);
        $res = $this->messages->sendTemplate($row->customer_phone, $name, $send['template_name'], $send['body_vars'], $buttons);
        if ($res['ok']) {
            $row->update(['contact_id' => $res['contact_id'] ?? $row->contact_id]);
            Log::info('[Shopify webhook] notification sent', ['order' => $row->shopify_order_id, 'event' => $eventKey]);

            return true;
        }
        $this->releaseClaim($row->id, $field);
        Log::warning('[Shopify webhook] notification not sent', ['order' => $row->shopify_order_id, 'event' => $eventKey, 'error' => $res['error']]);

        return false;
    }

    // ─── Handlers ────────────────────────────────────────────────────────────

    private function sendPaymentReceived(string $businessId, ShopifyOrder $row, array $order): void
    {
        if (! $this->settings->get()['payment_received_enabled'] || ! $row->customer_phone) {
            return;
        }
        if (! $this->automationsAllowed($businessId, $row->shopify_order_id, 'payment_received')) {
            return;
        }
        if (! $this->claimSend($row->id, 'payment_received_sent_at')) {
            return;
        }
        $this->deliver($row, 'payment_received', 'payment_received_sent_at', $this->trackingFromOrder($order));
    }

    private function handleOrderCreate(string $businessId, string $shopDomain, array $order): void
    {
        $this->carts->markCompletedByOrder($order);

        $row = $this->upsertOrder($shopDomain, $order);
        if (! $row || ! $this->automationsAllowed($businessId, $row->shopify_order_id, 'order_created')) {
            return;
        }
        $settings = $this->settings->get();

        if ($this->isCodOrder($order)) {
            if (! $settings['cod_enabled'] || ! $row->customer_phone) {
                return;
            }
            if (! $this->claimSend($row->id, 'cod_sent_at')) {
                return;
            }
            $sent = $this->deliver($row, 'cod', 'cod_sent_at', null, [
                0 => 'cod_confirm:'.$row->shopify_order_id,
                1 => 'cod_cancel:'.$row->shopify_order_id,
            ]);
            if ($sent) {
                $row->update(['cod_status' => 'pending']);
            }

            return;
        }

        if (! $row->customer_phone) {
            Log::info('[Shopify webhook] order has no phone — notification skipped', ['order' => $row->shopify_order_id]);

            return;
        }

        // Unpaid order + reminder on → "complete your payment" instead of the confirmation.
        $isPaid = ($order['financial_status'] ?? null) === 'paid';
        if (! $isPaid && $settings['payment_pending_enabled']) {
            if ($this->claimSend($row->id, 'payment_pending_sent_at')) {
                $this->deliver($row, 'payment_pending', 'payment_pending_sent_at', null);
            }

            return;
        }

        if (! $settings['order_confirmation_enabled']) {
            return;
        }
        if ($this->claimSend($row->id, 'confirmation_sent_at')) {
            $this->deliver($row, 'order_confirmation', 'confirmation_sent_at', null);
        }
    }

    /**
     * The WhatsApp shipping update for an order fulfilled from here. The fulfillments/create webhook
     * may fire too: the shipment_sent_at claim makes sure only one message goes out.
     */
    public function notifyShipment(ShopifyOrder $row, ?array $tracking): void
    {
        $this->sendShipmentNotification($row->business_id, $row, $tracking);
    }

    private function sendShipmentNotification(string $businessId, ShopifyOrder $row, ?array $tracking): void
    {
        if ($row->shipment_sent_at || ! $this->settings->get()['shipment_enabled'] || ! $row->customer_phone) {
            return;
        }
        if (! $this->automationsAllowed($businessId, $row->shopify_order_id, 'shipment')) {
            return;
        }
        // orders/fulfilled and fulfillments/create both fire for one shipment — only one wins.
        if (! $this->claimSend($row->id, 'shipment_sent_at')) {
            return;
        }
        if ($this->deliver($row, 'shipment', 'shipment_sent_at', $tracking)) {
            $row->update(['tracking' => $tracking ?? $row->tracking, 'fulfillment_status' => 'fulfilled']);
        }
    }

    private function handleOrderFulfilled(string $businessId, string $shopDomain, array $order): void
    {
        if ($row = $this->upsertOrder($shopDomain, $order)) {
            $this->sendShipmentNotification($businessId, $row, $this->trackingFromOrder($order));
        }
    }

    private function handleFulfillmentCreate(string $businessId, array $fulfillment): void
    {
        $orderId = isset($fulfillment['order_id']) ? (string) $fulfillment['order_id'] : '';
        $row = $orderId !== '' ? ShopifyOrder::query()->where('shopify_order_id', $orderId)->first() : null;
        if (! $row) {
            Log::info('[Shopify webhook] fulfillment for unknown order — skipped', ['order' => $orderId]);

            return;
        }
        $this->sendShipmentNotification($businessId, $row, [
            'number' => $fulfillment['tracking_number'] ?? null,
            'url' => $fulfillment['tracking_url'] ?? null,
            'company' => $fulfillment['tracking_company'] ?? null,
        ]);
    }

    private function handleFulfillmentUpdate(string $businessId, array $fulfillment): void
    {
        $status = strtolower((string) ($fulfillment['shipment_status'] ?? ''));
        if ($status !== 'delivered') {
            return;
        }
        $orderId = isset($fulfillment['order_id']) ? (string) $fulfillment['order_id'] : '';
        $this->sendOrderStatusNotification($businessId, $orderId, 'order_delivered', 'delivered_sent_at');
    }

    private function reflectCodPaid(string $businessId, ShopifyOrder $row, array $order): void
    {
        if ($row->cod_status === 'cancelled') {
            return;
        }
        if ($row->cod_status !== 'confirmed') {
            $row->update(['cod_status' => 'confirmed']);
        }
        $this->sendPaymentReceived($businessId, $row, $order);
    }

    private function handleOrderUpdated(string $businessId, string $shopDomain, array $order): void
    {
        $row = $this->upsertOrder($shopDomain, $order);
        if ($row && $this->isCodOrder($order) && ($order['financial_status'] ?? null) === 'paid') {
            $this->reflectCodPaid($businessId, $row, $order);
        }
    }

    private function handleOrderPaid(string $businessId, string $shopDomain, array $order): void
    {
        $row = $this->upsertOrder($shopDomain, $order);
        if (! $row) {
            return;
        }
        if ($this->isCodOrder($order)) {
            $this->reflectCodPaid($businessId, $row, $order);

            return;
        }
        $this->sendPaymentReceived($businessId, $row, $order);
    }

    private static function normalizeOrderId(mixed $raw): string
    {
        return $raw === null ? '' : preg_replace('#^.*/(\d+)$#', '$1', (string) $raw);
    }

    private static function deepFindOrderId(mixed $obj): string
    {
        if (! is_array($obj)) {
            return '';
        }
        foreach ($obj as $key => $val) {
            if ($key === 'order_id' && $val !== null) {
                return self::normalizeOrderId($val);
            }
            if (is_array($val) && ($found = self::deepFindOrderId($val)) !== '') {
                return $found;
            }
        }

        return '';
    }

    private function resolveFulfillmentOrderOrderId(string $businessId, string $shopDomain, array $body): string
    {
        $direct = self::normalizeOrderId($body['fulfillment_order']['order_id'] ?? $body['order_id'] ?? null) ?: self::deepFindOrderId($body);
        if ($direct !== '') {
            return $direct;
        }
        $foId = $body['fulfillment_order']['id'] ?? null;

        return $foId === null ? '' : self::normalizeOrderId($this->shopify->getOrderIdFromFulfillmentOrder($businessId, $shopDomain, (string) $foId));
    }

    private function sendOrderStatusNotification(string $businessId, string $orderId, string $eventKey, string $field): void
    {
        if ($orderId === '') {
            Log::warning('[Shopify webhook] order-status event with no resolvable order id', ['event' => $eventKey]);

            return;
        }
        $row = ShopifyOrder::query()->where('shopify_order_id', $orderId)->first();
        if (! $row || $row->{$field}) {
            return;
        }
        $settingKey = $eventKey === 'order_on_hold' ? 'order_on_hold_enabled' : 'order_delivered_enabled';
        if (! $this->settings->get()[$settingKey] || ! $row->customer_phone) {
            return;
        }
        if (! $this->automationsAllowed($businessId, $orderId, $eventKey) || ! $this->claimSend($row->id, $field)) {
            return;
        }
        $this->deliver($row, $eventKey, $field, $row->tracking);
    }

    /** Only rows predating the uninstall are removed (an immediate reinstall must survive). */
    private function handleAppUninstalled(string $shopDomain, ?\DateTimeInterface $uninstalledAt): void
    {
        $query = ShopifyConnection::withoutGlobalScope('business')->where('shop_domain', $shopDomain);
        if ($uninstalledAt) {
            $query->where('updated_at', '<=', $uninstalledAt);
        }
        $removed = $query->delete();
        $addonsEnded = $this->addon->endAddonsForShop($shopDomain, $uninstalledAt);
        Log::info('[Shopify webhook] app uninstalled — connection removed', ['shop' => $shopDomain, 'removed' => $removed, 'addons_ended' => $addonsEnded]);
    }
}
