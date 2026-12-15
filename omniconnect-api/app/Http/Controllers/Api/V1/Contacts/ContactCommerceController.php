<?php

namespace App\Http\Controllers\Api\V1\Contacts;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\Order;
use App\Models\ShopifyAbandonedCheckout;
use App\Models\ShopifyOrder;
use App\Models\WoocommerceOrder;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

/** GET /contacts/{id}/commerce — this customer's latest orders from every store, and carts they left open. */
class ContactCommerceController extends Controller
{
    private const LIMIT = 5;

    public function __invoke(string $id): JsonResponse
    {
        $contact = Contact::query()->findOrFail($id);
        // Store rows are linked to a contact only after a message went out; the phone finds the rest.
        $theirs = fn ($q) => $q->where(fn ($w) => $w->where('contact_id', $contact->id)
            ->when($contact->wa_id, fn ($x) => $x->orWhereIn('customer_phone', ['+'.$contact->wa_id, $contact->wa_id])));

        $chat = Order::query()->withCount('items')->where('contact_id', $contact->id)->latest()->limit(self::LIMIT)->get()
            ->map(fn (Order $o) => ['id' => $o->id, 'source' => 'omniconnect', 'number' => $o->reference(), 'total' => $o->total_amount, 'currency' => $o->currency,
                'status' => $o->status, 'payment_status' => $o->payment_status, 'items' => $o->items_count, 'date' => $o->ordered_at ?? $o->created_at]);
        $shopify = $theirs(ShopifyOrder::query())->latest()->limit(self::LIMIT)->get()
            ->map(fn (ShopifyOrder $o) => ['id' => $o->id, 'source' => 'shopify', 'number' => '#'.ltrim((string) $o->order_number, '#'), 'total' => $o->total_price, 'currency' => $o->currency,
                'status' => $o->fulfillment_status ?: 'unfulfilled', 'payment_status' => $o->financial_status, 'items' => count($o->line_items ?? []), 'date' => $o->created_at]);
        $woo = $theirs(WoocommerceOrder::query())->latest('ordered_at')->limit(self::LIMIT)->get()
            ->map(fn (WoocommerceOrder $o) => ['id' => $o->id, 'source' => 'woocommerce', 'number' => '#'.$o->order_number, 'total' => $o->total_price, 'currency' => $o->currency,
                'status' => $o->status, 'payment_status' => null, 'items' => count($o->line_items ?? []), 'date' => $o->ordered_at]);
        $carts = $theirs(ShopifyAbandonedCheckout::query())->whereIn('status', ['pending', 'processing', 'failed'])->latest()->limit(3)->get()
            ->map(fn (ShopifyAbandonedCheckout $c) => ['id' => $c->id, 'total' => $c->total_price, 'currency' => $c->currency,
                'items' => count($c->line_items ?? []), 'recovery_url' => $c->recovery_url, 'date' => $c->created_at]);

        return ApiResponse::success([
            'orders' => collect([...$chat, ...$shopify, ...$woo])->sortByDesc('date')->take(self::LIMIT)->values(),
            'carts' => $carts,
        ]);
    }
}
