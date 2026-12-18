<?php

namespace App\Services\Commerce;

use App\Models\Order;
use App\Models\ShopifyOrder;
use App\Models\WoocommerceOrder;
use App\Services\Shopify\ShopifyConfig;
use App\Services\Shopify\ShopifyOrderService;
use App\Services\Shopify\ShopifyService;
use App\Support\Tenant;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * One list of every order: our own (WhatsApp catalog and added by hand), Shopify and WooCommerce.
 *
 * Each source is read through its tenant model and mapped to the same columns with SQL CASE
 * expressions; filters are applied inside each source (so indexes still help), the sources are
 * joined with UNION ALL, and sorting + paging happen once on the result. Only the page's rows are
 * then loaded in full. Statuses are normalised:
 *   payment:     paid | pending | refunded | voided
 *   fulfillment: unfulfilled | partial | fulfilled
 *   status:      open | completed | cancelled
 */
class AllOrdersService
{
    public const SOURCES = ['own', 'shopify', 'woocommerce'];

    public const PAYMENT = ['paid', 'pending', 'refunded', 'voided'];

    public const FULFILLMENT = ['unfulfilled', 'partial', 'fulfilled'];

    public const STATUS = ['open', 'completed', 'cancelled'];

    public function __construct(private ShopifyService $shopify) {}

    /**
     * @param  array{source?: ?string, payment_status?: ?string, fulfillment_status?: ?string, status?: ?string, search?: ?string, from?: ?\DateTimeInterface, to?: ?\DateTimeInterface}  $f
     */
    public function paginate(array $f, int $perPage, int $page = 1): LengthAwarePaginator
    {
        $branches = collect(! empty($f['source']) ? [$f['source']] : self::SOURCES)
            ->map(fn (string $source) => $this->branch($source, $f))
            ->values();

        $union = $branches->shift();
        foreach ($branches as $branch) {
            $union->unionAll($branch);
        }
        $paginator = DB::query()->fromSub($union, 'all_orders')
            ->orderByDesc('placed_at')->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', max(1, $page));

        return $paginator->setCollection($this->hydrate(collect($paginator->items())));
    }

    // ─── Sources (normalised columns) ────────────────────────────────────────

    /** @return array<string, string> column => SQL expression */
    private function ownColumns(): array
    {
        return [
            'number' => 'NULL',
            'customer_name' => 'contact_name',
            'customer_phone' => 'contact_phone',
            'email' => 'NULL',
            'total' => 'total_amount',
            'payment' => "CASE payment_status WHEN 'paid' THEN 'paid' WHEN 'refunded' THEN 'refunded' ELSE 'pending' END",
            'fulfillment' => "CASE WHEN status = 'completed' THEN 'fulfilled' ELSE 'unfulfilled' END",
            'state' => "CASE status WHEN 'completed' THEN 'completed' WHEN 'cancelled' THEN 'cancelled' ELSE 'open' END",
            'placed_at' => 'COALESCE(ordered_at, created_at)',
        ];
    }

    private function shopifyColumns(): array
    {
        return [
            'number' => 'order_number',
            'customer_name' => 'customer_name',
            'customer_phone' => 'customer_phone',
            'email' => 'email',
            'total' => 'total_price',
            'payment' => "CASE WHEN financial_status IN ('paid', 'partially_refunded') THEN 'paid' WHEN financial_status = 'refunded' THEN 'refunded' WHEN financial_status = 'voided' THEN 'voided' ELSE 'pending' END",
            'fulfillment' => "CASE WHEN fulfillment_status = 'fulfilled' THEN 'fulfilled' WHEN fulfillment_status = 'partial' THEN 'partial' ELSE 'unfulfilled' END",
            'state' => "CASE WHEN cancelled_at IS NOT NULL THEN 'cancelled' WHEN fulfillment_status = 'fulfilled' THEN 'completed' ELSE 'open' END",
            'placed_at' => 'COALESCE(ordered_at, created_at)',
        ];
    }

    private function wooColumns(): array
    {
        return [
            'number' => 'order_number',
            'customer_name' => 'customer_name',
            'customer_phone' => 'customer_phone',
            'email' => 'email',
            'total' => 'total_price',
            'payment' => "CASE WHEN status IN ('processing', 'completed') THEN 'paid' WHEN status = 'refunded' THEN 'refunded' WHEN status IN ('cancelled', 'failed') THEN 'voided' ELSE 'pending' END",
            'fulfillment' => "CASE WHEN status = 'completed' THEN 'fulfilled' ELSE 'unfulfilled' END",
            'state' => "CASE WHEN status IN ('cancelled', 'failed') THEN 'cancelled' WHEN status IN ('completed', 'refunded') THEN 'completed' ELSE 'open' END",
            'placed_at' => 'COALESCE(ordered_at, created_at)',
        ];
    }

    /** One source with the shared columns in the same order (UNION matches by position) and the filters applied. */
    private function branch(string $source, array $f): Builder
    {
        [$q, $cols] = match ($source) {
            'own' => [Order::query()->toBase(), $this->ownColumns()],
            'shopify' => [ShopifyOrder::query()->toBase(), $this->shopifyColumns()],
            default => [WoocommerceOrder::query()->toBase(), $this->wooColumns()],
        };
        $q->select('id')->selectRaw('? as source', [$source])->addSelect('contact_id', 'currency');
        foreach ($cols as $as => $expr) {
            $q->selectRaw("{$expr} as {$as}");
        }

        return $this->filter($q, $cols, $f);
    }

    private function filter(Builder $q, array $cols, array $f): Builder
    {
        foreach (['payment' => 'payment_status', 'fulfillment' => 'fulfillment_status', 'state' => 'status'] as $col => $key) {
            if (! empty($f[$key])) {
                $q->whereRaw("({$cols[$col]}) = ?", [$f[$key]]);
            }
        }
        if (! empty($f['from'])) {
            $q->whereRaw("({$cols['placed_at']}) >= ?", [$f['from']]);
        }
        if (! empty($f['to'])) {
            $q->whereRaw("({$cols['placed_at']}) <= ?", [$f['to']]);
        }
        $search = ltrim(trim((string) ($f['search'] ?? '')), '#');
        if ($search !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $q->where(function (Builder $w) use ($cols, $like, $search) {
                foreach (['number', 'customer_name', 'customer_phone', 'email'] as $col) {
                    if ($cols[$col] !== 'NULL') {
                        $w->orWhere($cols[$col], 'like', $like);
                    }
                }
                if ($cols['number'] === 'NULL') {
                    // Our own orders are shown as "#" + the first 8 characters of their id.
                    $w->orWhere('id', 'like', addcslashes(strtolower($search), '%_\\').'%');
                }
            });
        }

        return $q;
    }

    // ─── Page rows ───────────────────────────────────────────────────────────

    private function hydrate($rows)
    {
        $ids = fn ($source) => $rows->where('source', $source)->pluck('id')->all();
        $own = Order::query()->withCount('items')->whereIn('id', $ids('own'))->get()->keyBy('id');
        $shopify = ShopifyOrder::query()->whereIn('id', $ids('shopify'))->get()->keyBy('id');
        $woo = WoocommerceOrder::query()->whereIn('id', $ids('woocommerce'))->get()->keyBy('id');

        // As on the order page: only orders of the store connected now can be fulfilled.
        $store = $shopify->isNotEmpty() ? $this->shopify->connectionFor(Tenant::idOrFail())?->shop_domain : null;

        return $rows->map(function ($r) use ($own, $shopify, $woo, $store) {
            $model = match ($r->source) {
                'own' => $own->get($r->id),
                'shopify' => $shopify->get($r->id),
                default => $woo->get($r->id),
            };
            [$number, $items, $raw, $extra] = match ($r->source) {
                'own' => [$model?->reference(), (int) ($model?->items_count ?? 0), $model?->status, ['channel' => $model?->source ?: 'whatsapp']],
                'shopify' => [$r->number, count((array) $model?->line_items), $model?->financial_status,
                    ['can_fulfil' => $model && $store !== null && $model->shop_domain === $store && ShopifyOrderService::fulfillable($model), 'is_cod' => (bool) ($model?->payment_gateway && preg_match(ShopifyConfig::COD_GATEWAY_RE, $model->payment_gateway))]],
                default => [$r->number ? (str_starts_with((string) $r->number, '#') ? $r->number : '#'.$r->number) : null, count((array) $model?->line_items), $model?->status, []],
            };

            return [
                'id' => $r->id,
                'source' => $r->source,
                'number' => $number,
                'contact_id' => $r->contact_id,
                'customer_name' => $r->customer_name,
                'customer_phone' => $r->customer_phone,
                'email' => $r->email,
                'currency' => $r->currency,
                'total' => $r->total !== null ? round((float) $r->total, 2) : null,
                'payment_status' => $r->payment,
                'fulfillment_status' => $r->fulfillment,
                'status' => $r->state,
                'source_status' => $raw,
                'item_count' => $items,
                'placed_at' => $r->placed_at ? Carbon::parse($r->placed_at, 'UTC')->toIso8601String() : null,
            ] + $extra;
        })->values();
    }
}
