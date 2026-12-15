<?php

namespace App\Services\WooCommerce;

use App\Jobs\WooCommerce\SyncWooCommerceStore;
use App\Models\DiscountCode;
use App\Models\Product;
use App\Models\User;
use App\Models\WoocommerceConnection;
use App\Models\WoocommerceOrder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Connects, disconnects and describes the WooCommerce store, and mirrors discount codes into it. Tenant context. */
class WooCommerceService
{
    public const TOPICS = ['order.created', 'order.updated', 'product.created', 'product.updated', 'product.deleted'];

    public function __construct(private WooCommerceClient $client) {}

    public function connection(): ?WoocommerceConnection
    {
        return WoocommerceConnection::query()->first();
    }

    public function connect(string $storeUrl, string $key, string $secret, User $user): WoocommerceConnection
    {
        $url = WooCommerceClient::storeUrl($storeUrl);
        $existing = $this->connection();
        if ($existing && $existing->store_url !== $url) {
            throw new WooCommerceException('Another store is connected. Disconnect it first.');
        }
        $c = $existing ?? new WoocommerceConnection(['webhook_secret_encrypted' => Str::random(48)]);
        $c->fill([
            'store_url' => $url, 'consumer_key_encrypted' => $key, 'consumer_secret_encrypted' => $secret, 'connected_by' => $user->id,
        ]);
        // Nothing is saved until the keys have proved themselves, reading and writing.
        $c->currency = strtoupper((string) ($this->client->get($c, 'settings/general/woocommerce_currency')['value'] ?? '')) ?: null;
        $c->store_name = parse_url($url, PHP_URL_HOST);
        if (! $c->exists) {
            $c->id = (string) Str::uuid();
        }
        $c->webhook_ids = $this->ensureWebhooks($c);
        $c->save();
        $this->startSync($c);

        return $c->refresh();
    }

    public static function webhookUrl(WoocommerceConnection $c): string
    {
        return rtrim((string) config('app.url'), '/').'/api/v1/connectors/woocommerce/webhook/'.$c->id;
    }

    /**
     * Create missing webhooks and switch back on those WooCommerce turned off after failed deliveries.
     *
     * @return array<string, int> topic => id
     */
    public function ensureWebhooks(WoocommerceConnection $c): array
    {
        $ids = (array) $c->webhook_ids;
        foreach (self::TOPICS as $topic) {
            if (isset($ids[$topic])) {
                try {
                    $hook = $this->client->get($c, 'webhooks/'.$ids[$topic]);
                    if (($hook['status'] ?? '') !== 'active' || ($hook['delivery_url'] ?? '') !== self::webhookUrl($c)) {
                        $this->client->call($c, 'PUT', 'webhooks/'.$ids[$topic], [], ['status' => 'active', 'delivery_url' => self::webhookUrl($c)]);
                    }

                    continue;
                } catch (WooCommerceException $e) {
                    if ($e->getCode() !== 404) {
                        throw $e;
                    }
                }
            }
            [$hook] = $this->client->call($c, 'POST', 'webhooks', [], [
                'name' => 'OmniConnect '.$topic, 'topic' => $topic, 'status' => 'active',
                'delivery_url' => self::webhookUrl($c), 'secret' => $c->webhook_secret_encrypted,
            ]);
            $ids[$topic] = (int) ($hook['id'] ?? 0);
        }

        return $ids;
    }

    /** False when a sync is already running. */
    public function startSync(WoocommerceConnection $c): bool
    {
        $started = now()->startOfSecond();
        $claimed = WoocommerceConnection::whereKey($c->id)->where(fn ($q) => $q->where('sync_status', '<>', 'running')
            ->orWhereNull('sync_progress_at')->orWhere('sync_progress_at', '<', now()->subMinutes(WoocommerceConnection::STALLED_MINUTES)))
            ->update(['sync_status' => 'running', 'sync_error' => null, 'sync_started_at' => $started, 'sync_progress_at' => $started]);
        if ($claimed) {
            SyncWooCommerceStore::dispatch($c->business_id, $c->id, $started->timestamp);
        }

        return $claimed > 0;
    }

    /** Products and orders already copied stay; products become editable here. */
    public function disconnect(): void
    {
        if (! $c = $this->connection()) {
            return;
        }
        foreach ((array) $c->webhook_ids as $id) {
            try {
                $this->client->call($c, 'DELETE', 'webhooks/'.$id, ['force' => 'true']);
            } catch (\Throwable $e) {
                Log::info('[woocommerce] webhook not removed', ['connection' => $c->id, 'error' => $e->getMessage()]);
            }
        }
        $c->delete();
        // Their ids belong to the store that just left.
        DiscountCode::query()->update(['woocommerce_coupon_id' => null, 'store_error' => null]);
    }

    public function status(): array
    {
        if (! $c = $this->connection()) {
            return ['connected' => false];
        }
        $orders = fn () => WoocommerceOrder::query()->where('external_id', 'like', addcslashes($c->externalPrefix(), '%_\\').'%');

        return [
            'connected' => true,
            'store_url' => $c->store_url,
            'store_name' => $c->store_name,
            'currency' => $c->currency,
            'order_messages' => $c->order_messages,
            'sync_status' => $c->sync_status === 'running' && ! $c->isSyncing() ? 'failed' : $c->sync_status,
            'sync_error' => $c->sync_error,
            'last_synced_at' => $c->last_synced_at?->toIso8601String(),
            'connected_at' => $c->created_at?->toIso8601String(),
            'products_count' => Product::query()->where('source', WoocommerceConnection::SOURCE)->count(),
            'orders_count' => $orders()->count(),
        ];
    }

    /** Copy a discount code into the store as a coupon. A store problem is kept on the code, never thrown. */
    public function pushCoupon(DiscountCode $code): void
    {
        $c = $this->connection();
        if (! $c) {
            return;
        }
        // WooCommerce prices coupons in its own currency.
        if ($code->type === DiscountCode::FIXED && $c->currency && $code->currency !== $c->currency) {
            $code->update(['store_error' => "Your store sells in {$c->currency}, so this {$code->currency} code only works on WhatsApp orders."]);

            return;
        }
        $body = [
            'code' => $code->code,
            'discount_type' => $code->type === DiscountCode::PERCENT ? 'percent' : 'fixed_cart',
            'amount' => (string) $code->value,
            // WooCommerce has no "paused": an inactive code is an expired one.
            'date_expires_gmt' => $code->is_active ? $code->expires_at?->utc()->format('Y-m-d\TH:i:s') : now()->subDay()->utc()->format('Y-m-d\TH:i:s'),
            'usage_limit' => $code->max_uses,
            'usage_limit_per_user' => $code->once_per_customer ? 1 : null,
            'minimum_amount' => (string) ($code->min_order_amount ?? '0'),
        ];
        try {
            [$coupon] = $this->client->call($c, $code->woocommerce_coupon_id ? 'PUT' : 'POST', 'coupons'.($code->woocommerce_coupon_id ? '/'.$code->woocommerce_coupon_id : ''), [], $body);
            $code->update(['woocommerce_coupon_id' => (string) ($coupon['id'] ?? '') ?: null, 'store_error' => null]);
        } catch (WooCommerceException $e) {
            $code->update(['store_error' => mb_substr('Not in your WooCommerce store: '.$e->getMessage(), 0, 500)]);
        }
    }

    public function deleteCoupon(DiscountCode $code): void
    {
        if (! $code->woocommerce_coupon_id || ! $c = $this->connection()) {
            return;
        }
        try {
            $this->client->call($c, 'DELETE', 'coupons/'.$code->woocommerce_coupon_id, ['force' => 'true']);
        } catch (WooCommerceException $e) {
            if ($e->getCode() !== 404) {
                throw $e; // Deleting it here only would leave a working code in the store.
            }
        }
    }
}
