<?php

namespace App\Services\WooCommerce;

use App\Models\Business;
use App\Models\Contact;
use App\Models\Product;
use App\Models\WoocommerceConnection;
use App\Models\WoocommerceOrder;
use App\Services\Commerce\CatalogAutomationService;
use App\Services\Commerce\CommerceConstants;
use App\Services\Commerce\ProductCatalogSyncService;
use App\Services\Payments\PaymentsUtil;
use App\Services\Shopify\ShopifyPhone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Copies products and orders from the store, and sends order messages. Tenant context. */
class WooCommerceSyncService
{
    /** WooCommerce order status → order automation event. */
    private const STATUS_EVENTS = [
        'processing' => 'order_processing', 'completed' => 'order_completed', 'cancelled' => 'order_cancelled', 'refunded' => 'refund',
    ];

    private static function time(mixed $gmt): ?CarbonImmutable
    {
        return is_string($gmt) && $gmt !== '' ? CarbonImmutable::parse($gmt, 'UTC') : null;
    }

    private static function money(mixed $v): ?float
    {
        return is_numeric($v) && (float) $v >= 0 ? min((float) $v, CommerceConstants::PRODUCT_PRICE_MAX) : null;
    }

    private static function text(mixed $html): string
    {
        $text = html_entity_decode(strip_tags(preg_replace('#<(br|/p|/li|/h\d)[^>]*>#i', "\n", (string) $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace(["/[ \t\x{00A0}]+/u", "/\n\s*\n+/u"], [' ', "\n"], $text));
    }

    // ── Products ─────────────────────────────────────────────────────

    public function saveProduct(WoocommerceConnection $c, array $p, ?\DateTimeInterface $seenAt = null): void
    {
        $id = $p['id'] ?? null;
        $name = self::text($p['name'] ?? '');
        if (! $id) {
            return;
        }
        if (($p['status'] ?? 'publish') !== 'publish' || ($p['catalog_visibility'] ?? '') === 'hidden' || $name === '') {
            $this->removeProduct($c, $id);

            return;
        }
        $product = Product::query()->firstOrNew(['external_id' => $c->externalId($id)]);
        $seen = $seenAt ? ['store_seen_at' => $seenAt] : [];
        $updated = self::time($p['date_modified_gmt'] ?? null);
        // Deliveries can arrive out of order: an older copy never replaces a newer one.
        if ($product->exists && $updated && $product->external_updated_at?->gt($updated)) {
            $product->forceFill($seen)->save();

            return;
        }
        $price = self::money($p['price'] ?? null);
        $regular = self::money($p['regular_price'] ?? null);
        $inStock = ($p['stock_status'] ?? 'instock') !== 'outofstock';
        $values = [
            'source' => WoocommerceConnection::SOURCE,
            'name' => mb_substr($name, 0, 255),
            'sku' => mb_substr((string) ($p['sku'] ?? ''), 0, 100) ?: null,
            // A product with options has no regular price of its own: "price" is its cheapest option.
            'price' => $regular ?? $price,
            'sale_price' => $regular !== null && $price !== null && $price < $regular ? $price : null,
            'currency' => $c->currency,
            'stock' => ! empty($p['manage_stock']) && isset($p['stock_quantity']) ? max(0, (int) $p['stock_quantity']) : null,
            'availability' => $inStock ? 'in_stock' : 'out_of_stock',
            'description' => mb_substr(self::text(($p['short_description'] ?? '') ?: ($p['description'] ?? '')), 0, CommerceConstants::PRODUCT_DESCRIPTION_MAX_LENGTH) ?: null,
            'image_url' => self::url($p['images'][0]['src'] ?? null),
            'product_url' => self::url($p['permalink'] ?? null),
        ];
        $product->forceFill($values);
        // Out of date in the WhatsApp catalog until the next sync there.
        if ($product->exists && $product->meta_synced_at && $product->isDirty(array_keys($values))) {
            $product->meta_synced_at = null;
        }
        $product->forceFill(['external_updated_at' => $updated] + $seen)->save();
    }

    private static function url(mixed $url): ?string
    {
        return is_string($url) && strlen($url) <= 2048 && preg_match('#^https?://#i', $url) ? $url : null;
    }

    public function removeProduct(WoocommerceConnection $c, int|string $id): void
    {
        if ($product = Product::query()->where('external_id', $c->externalId($id))->first()) {
            $this->remove($product);
        }
    }

    /** Products the full run did not meet are gone from the store. */
    public function removeUnseen(WoocommerceConnection $c, \DateTimeInterface $since): void
    {
        Product::query()->where('source', WoocommerceConnection::SOURCE)
            ->where('external_id', 'like', addcslashes($c->externalPrefix(), '%_\\').'%')
            ->where(fn ($q) => $q->whereNull('store_seen_at')->orWhere('store_seen_at', '<', $since))
            // Added by a webhook while the run was going on.
            ->where('created_at', '<', $since)
            ->get()->each(fn (Product $p) => $this->remove($p));
    }

    private function remove(Product $product): void
    {
        if ($business = Business::find($product->business_id)) {
            app(ProductCatalogSyncService::class)->remove($business, $product);
        }
        $product->delete();
    }

    // ── Orders ───────────────────────────────────────────────────────

    /** @param bool $live true for a webhook: only those may message the customer */
    public function saveOrder(WoocommerceConnection $c, array $o, bool $live): void
    {
        $status = (string) ($o['status'] ?? '');
        if (empty($o['id']) || in_array($status, ['', 'checkout-draft', 'auto-draft', 'trash'], true)) {
            return;
        }
        $updated = self::time($o['date_modified_gmt'] ?? null);
        $billing = (array) ($o['billing'] ?? []);
        $phone = ShopifyPhone::toE164($billing['phone'] ?? null, $billing['country'] ?? null);
        $waId = $phone ? substr($phone, 1) : null;

        [$order, $events] = DB::transaction(function () use ($c, $o, $status, $updated, $billing, $phone, $waId, $live) {
            $key = ['external_id' => $c->externalId($o['id'])];
            WoocommerceOrder::query()->createOrFirst($key);
            $order = WoocommerceOrder::query()->where($key)->lockForUpdate()->first();
            if ($updated && $order->external_updated_at?->gt($updated)) {
                return [$order, []];
            }
            $before = $order->status;
            $name = trim(($billing['first_name'] ?? '').' '.($billing['last_name'] ?? ''));
            $order->fill([
                'order_number' => mb_substr((string) ($o['number'] ?? $o['id']), 0, 32),
                'contact_id' => $order->contact_id ?? ($waId ? Contact::query()->where('wa_id', $waId)->value('id') : null),
                'customer_name' => mb_substr($name, 0, 255) ?: null,
                'customer_phone' => $phone,
                'email' => mb_substr((string) ($billing['email'] ?? ''), 0, 255) ?: null,
                'currency' => mb_substr((string) ($o['currency'] ?? ''), 0, 8) ?: $c->currency,
                'total_price' => is_numeric($o['total'] ?? null) ? $o['total'] : null,
                'discount_total' => is_numeric($o['discount_total'] ?? null) ? $o['discount_total'] : null,
                'status' => mb_substr($status, 0, 32),
                'payment_method' => mb_substr((string) ($o['payment_method_title'] ?? ''), 0, 128) ?: null,
                'line_items' => array_map(fn ($i) => [
                    'name' => (string) ($i['name'] ?? ''), 'quantity' => (int) ($i['quantity'] ?? 1), 'total' => $i['total'] ?? null, 'sku' => $i['sku'] ?? null,
                ], array_slice((array) ($o['line_items'] ?? []), 0, 100)),
                'ordered_at' => self::time($o['date_created_gmt'] ?? null),
                'external_updated_at' => $updated,
            ]);
            $sent = (array) $order->messages_sent;
            $events = $live && $c->order_messages && $phone && $order->ordered_at?->gt(now()->subDays(60))
                ? array_values(array_diff($this->eventsFor($before, $status, $order), $sent)) : [];
            $order->messages_sent = array_merge($sent, $events);
            $order->save();

            return [$order, $events];
        });

        foreach ($events as $event) {
            $this->message($order, $event, $waId);
        }
    }

    /** @return list<string> */
    private function eventsFor(?string $before, string $status, WoocommerceOrder $order): array
    {
        // "pending" is an unpaid checkout: the order counts as placed once it moves on.
        $placed = in_array($status, ['on-hold', 'processing', 'completed'], true) && in_array($before, [null, 'pending', 'failed'], true);
        if ($placed) {
            // An old order seen for the first time is not a new one.
            return $before !== null || $order->ordered_at?->gt(now()->subDay()) ? ['order_placed'] : [];
        }

        return $before !== null && $before !== $status && isset(self::STATUS_EVENTS[$status]) ? [self::STATUS_EVENTS[$status]] : [];
    }

    private function message(WoocommerceOrder $order, string $event, string $waId): void
    {
        $contact = Contact::query()->where('wa_id', $waId)->first();
        if (! $contact) {
            [$country, $national] = ShopifyPhone::split($waId);
            $contact = Contact::create([
                'name' => $order->customer_name ?: $waId, 'country_code' => $country, 'phone' => $national,
                'wa_id' => $waId, 'source' => WoocommerceConnection::SOURCE, 'allow_campaign' => false,
            ]);
        }
        if ($order->contact_id !== $contact->id) {
            $order->update(['contact_id' => $contact->id]);
        }
        $currency = strtoupper($order->currency ?: 'USD');
        $amount = PaymentsUtil::formatAmount((float) $order->total_price, $currency);
        $ref = '#'.$order->order_number;
        $name = $order->customer_name ?: $contact->name;
        app(CatalogAutomationService::class)->notify($event, [
            'ctx' => ['customer_name' => $name, 'order_number' => $ref, 'order_total' => $amount, 'currency' => $currency, 'payment_url' => ''],
            'contact_id' => $contact->id,
            'fallback_text' => match ($event) {
                'order_placed' => "🛒 Thanks, {$name}! We've received your order {$ref} ({$amount}).",
                'order_processing' => "📦 Your order {$ref} is now being prepared.",
                'order_completed' => "🚚 Your order {$ref} is complete. Thank you for shopping with us.",
                'order_cancelled' => "Your order {$ref} has been cancelled. If this wasn't expected, reply here and we'll help.",
                default => "↩️ Your refund of {$amount} for order {$ref} has been processed.",
            },
        ]);
    }
}
