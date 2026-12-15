<?php

namespace App\Http\Controllers\Api\V1\Commerce;

use App\Http\Controllers\Controller;
use App\Jobs\WooCommerce\ProcessWooCommerceWebhook;
use App\Models\WoocommerceConnection;
use App\Models\WoocommerceOrder;
use App\Services\WooCommerce\WooCommerceException;
use App\Services\WooCommerce\WooCommerceService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Commerce → WooCommerce: connect a store with its own keys, copy products and orders. */
class WooCommerceController extends Controller
{
    use Concerns;

    public function __construct(private WooCommerceService $woo) {}

    public function status(): JsonResponse
    {
        return ApiResponse::success($this->woo->status());
    }

    public function connect(Request $request): JsonResponse
    {
        $data = $request->validate([
            'store_url' => ['required', 'string', 'max:255'],
            'consumer_key' => ['required', 'string', 'max:100', 'regex:/^ck_[A-Za-z0-9]+$/'],
            'consumer_secret' => ['required', 'string', 'max:100', 'regex:/^cs_[A-Za-z0-9]+$/'],
        ], [
            'consumer_key.regex' => 'The consumer key starts with ck_.',
            'consumer_secret.regex' => 'The consumer secret starts with cs_.',
        ]);
        try {
            $this->woo->connect($data['store_url'], $data['consumer_key'], $data['consumer_secret'], $request->user());
        } catch (WooCommerceException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }

        return ApiResponse::success($this->woo->status(), 'Store connected. Products and orders are being copied.');
    }

    public function settings(Request $request): JsonResponse
    {
        $data = $request->validate(['order_messages' => ['required', 'boolean']]);
        $this->woo->connection()?->update($data);

        return ApiResponse::success($this->woo->status(), 'Saved');
    }

    public function sync(): JsonResponse
    {
        if (! $c = $this->woo->connection()) {
            return ApiResponse::error('Connect your store first.', 409);
        }

        return $this->woo->startSync($c)
            ? ApiResponse::success($this->woo->status(), 'Sync started.')
            : ApiResponse::error('A sync is already running.', 409);
    }

    public function disconnect(): JsonResponse
    {
        $this->woo->disconnect();

        return ApiResponse::success(['connected' => false], 'Store disconnected.');
    }

    public function orders(Request $request): JsonResponse
    {
        $q = WoocommerceOrder::query();
        if ($request->filled('status')) {
            $q->where('status', (string) $request->query('status'));
        }
        if (($search = trim((string) $request->query('search', ''))) !== '') {
            $like = '%'.addcslashes(ltrim($search, '#'), '%_\\').'%';
            $q->where(fn ($w) => $w->where('order_number', 'like', $like)->orWhere('customer_name', 'like', $like)
                ->orWhere('customer_phone', 'like', $like)->orWhere('email', 'like', $like));
        }
        $sort = in_array($request->query('sort'), ['ordered_at', 'total_price', 'customer_name'], true) ? $request->query('sort') : 'ordered_at';

        return ApiResponse::paginated($q->orderBy($sort, $request->query('order') === 'asc' ? 'asc' : 'desc')->paginate($this->perPage($request)));
    }

    /** POST /connectors/woocommerce/webhook/{id} — public; the signature is the base64 HMAC-SHA256 of the raw body. */
    public function webhook(Request $request, string $id): JsonResponse
    {
        $c = WoocommerceConnection::withoutGlobalScopes()->find($id);
        $raw = $request->getContent();
        if (! $c) {
            return ApiResponse::error('Unknown store.', 404);
        }
        // WooCommerce checks a new webhook with an unsigned "webhook_id=…" body.
        if (preg_match('/^webhook_id=\d+$/', $raw)) {
            return ApiResponse::success(null, 'OK');
        }
        $expected = base64_encode(hash_hmac('sha256', $raw, $c->webhook_secret_encrypted, true));
        if (! hash_equals($expected, (string) $request->header('X-WC-Webhook-Signature'))) {
            return ApiResponse::error('Invalid signature.', 401);
        }
        $payload = json_decode($raw, true);
        if (is_array($payload)) {
            ProcessWooCommerceWebhook::dispatch($c->business_id, $c->id, (string) $request->header('X-WC-Webhook-Topic'), $payload);
        }

        return ApiResponse::success(null, 'OK');
    }
}
