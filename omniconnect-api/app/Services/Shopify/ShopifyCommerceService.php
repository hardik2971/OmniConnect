<?php

namespace App\Services\Shopify;

use App\Models\ShopifyAbandonedCheckout;
use App\Models\ShopifyConnection;
use App\Models\ShopifyOrder;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/** Orders / abandoned checkouts lists and dashboard counters (tenant context). */
class ShopifyCommerceService
{
    public const COD_STATUSES = ['pending', 'confirmed', 'cancelled'];

    public const CHECKOUT_STATUSES = ['pending', 'processing', 'recovered', 'completed', 'cancelled', 'failed'];

    private static function perPage(array $q): int
    {
        return max(1, min(100, (int) ($q['per_page'] ?? 20) ?: 20));
    }

    private static function sort(array $q, array $allowed): array
    {
        $sort = in_array($q['sort'] ?? null, $allowed, true) ? $q['sort'] : 'created_at';
        $order = strtolower((string) ($q['order'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';

        return [$sort, $order];
    }

    public function listOrders(array $q): LengthAwarePaginator
    {
        $query = ShopifyOrder::query();
        if (in_array($q['cod_status'] ?? null, self::COD_STATUSES, true)) {
            $query->where('cod_status', $q['cod_status']);
        }
        if (is_string($q['financial_status'] ?? null) && $q['financial_status'] !== '') {
            $query->where('financial_status', strtolower($q['financial_status']));
        }
        if (is_string($q['fulfillment_status'] ?? null) && $q['fulfillment_status'] !== '') {
            // Shopify sends null until something ships.
            $query->where(fn ($w) => $q['fulfillment_status'] === 'unfulfilled'
                ? $w->whereNull('fulfillment_status')->orWhereIn('fulfillment_status', ['', 'unfulfilled'])
                : $w->where('fulfillment_status', strtolower($q['fulfillment_status'])));
        }
        if ($search = trim((string) ($q['search'] ?? ''))) {
            $like = '%'.$search.'%';
            $query->where(fn ($w) => $w->where('order_number', 'like', $like)->orWhere('email', 'like', $like)
                ->orWhere('customer_name', 'like', $like)->orWhere('customer_phone', 'like', $like));
        }
        [$sort, $order] = self::sort($q, ['created_at', 'order_number', 'total_price', 'customer_name']);

        return $query->orderBy($sort, $order)->paginate(self::perPage($q), ['*'], 'page', max(1, (int) ($q['page'] ?? 1)));
    }

    public function transformOrder(ShopifyOrder $r): array
    {
        $items = is_array($r->line_items) ? $r->line_items : [];

        return [
            'id' => $r->id,
            'order_number' => $r->order_number,
            'contact_id' => $r->contact_id,
            'customer_name' => $r->customer_name,
            'customer_phone' => $r->customer_phone,
            'email' => $r->email,
            'currency' => $r->currency,
            'total_price' => $r->total_price,
            'financial_status' => $r->financial_status,
            'fulfillment_status' => $r->fulfillment_status,
            'payment_gateway' => $r->payment_gateway,
            'is_cod' => (bool) ($r->payment_gateway && preg_match(ShopifyConfig::COD_GATEWAY_RE, $r->payment_gateway)),
            'cod_status' => $r->cod_status,
            'item_count' => count($items),
            'line_items' => $items,
            'tracking' => $r->tracking,
            'order_status_url' => $r->order_status_url,
            'confirmation_sent_at' => $r->confirmation_sent_at?->toIso8601String(),
            'shipment_sent_at' => $r->shipment_sent_at?->toIso8601String(),
            'cancelled_at' => $r->cancelled_at?->toIso8601String(),
            // When it was placed in Shopify; rows stored before we kept that fall back to when we got it.
            'placed_at' => ($r->ordered_at ?? $r->created_at)?->toIso8601String(),
            'created_at' => $r->created_at?->toIso8601String(),
        ];
    }

    public function listAbandonedCheckouts(array $q): LengthAwarePaginator
    {
        $query = ShopifyAbandonedCheckout::query();
        if (in_array($q['status'] ?? null, self::CHECKOUT_STATUSES, true)) {
            $query->where('status', $q['status']);
        }
        if ($search = trim((string) ($q['search'] ?? ''))) {
            $like = '%'.$search.'%';
            $query->where(fn ($w) => $w->where('customer_name', 'like', $like)
                ->orWhere('customer_phone', 'like', $like)->orWhere('email', 'like', $like));
        }
        [$sort, $order] = self::sort($q, ['created_at', 'total_price', 'status']);

        return $query->orderBy($sort, $order)->paginate(self::perPage($q), ['*'], 'page', max(1, (int) ($q['page'] ?? 1)));
    }

    public function transformCheckout(ShopifyAbandonedCheckout $r): array
    {
        return [
            'id' => $r->id,
            'customer_name' => $r->customer_name,
            'customer_phone' => $r->customer_phone,
            'email' => $r->email,
            'currency' => $r->currency,
            'total_price' => $r->total_price,
            'recovery_url' => $r->recovery_url,
            'line_items' => $r->line_items ?? [],
            'status' => $r->status,
            'scheduled_for' => $r->scheduled_for?->toIso8601String(),
            'recovery_sent_at' => $r->recovery_sent_at?->toIso8601String(),
            'created_at' => $r->created_at?->toIso8601String(),
        ];
    }

    /** @param array{from?: \DateTimeInterface, to?: \DateTimeInterface} $range when the order or cart was started; empty = all time */
    public function stats(array $range = []): array
    {
        $within = fn ($q) => isset($range['from'], $range['to']) ? $q->whereBetween('created_at', [$range['from'], $range['to']]) : $q;
        $orders = fn () => $within(ShopifyOrder::query());
        $carts = fn () => $within(ShopifyAbandonedCheckout::query());
        // Money is reported in the shop's currency (orders in other currencies are left out of the sums).
        $currency = ShopifyConnection::query()->value('currency')
            ?: ShopifyOrder::query()->whereNotNull('currency')->latest('created_at')->value('currency');
        $inCurrency = fn ($q) => $currency ? $q->where(fn ($w) => $w->where('currency', $currency)->orWhereNull('currency')) : $q;

        return [
            'currency' => $currency,
            'revenue' => round((float) $inCurrency($orders())->where(fn ($w) => $w->whereNull('financial_status')
                ->orWhereNotIn('financial_status', ['refunded', 'voided']))->sum('total_price'), 2),
            'recovered_revenue' => round((float) $inCurrency($carts())->where('status', 'recovered')->sum('total_price'), 2),
            'orders' => [
                'total' => $orders()->count(),
                'cod_pending' => $orders()->where('cod_status', 'pending')->count(),
                'cod_confirmed' => $orders()->where('cod_status', 'confirmed')->count(),
                'cod_cancelled' => $orders()->where('cod_status', 'cancelled')->count(),
            ],
            'carts' => [
                'total' => $carts()->count(),
                'recovered' => $carts()->where('status', 'recovered')->count(),
                'completed' => $carts()->where('status', 'completed')->count(),
                'pending' => $carts()->where('status', 'pending')->count(),
                'reminded' => $carts()->whereNotNull('recovery_sent_at')->count(),
            ],
            'abandoned_value' => round((float) $inCurrency($carts())->sum('total_price'), 2),
        ];
    }
}
