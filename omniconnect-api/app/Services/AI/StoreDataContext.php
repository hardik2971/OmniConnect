<?php

namespace App\Services\AI;

use App\Models\Conversation;
use App\Models\Order;
use App\Models\Product;
use App\Models\ShopifyOrder;
use App\Services\Commerce\ProductSearch;

/** Live shop facts for an AI agent: products that fit the question, and the orders of the customer in this chat only. */
class StoreDataContext
{
    private const PRODUCTS = 10;

    private const ORDERS = 5;

    public function for(string $question, ?Conversation $conversation): ?string
    {
        $parts = array_filter([$this->products($question), $conversation ? $this->orders($conversation->contact_id) : null]);

        return $parts ? "LIVE SHOP DATA (current prices, stock and order status; more reliable than any other text):\n\n".implode("\n\n", $parts) : null;
    }

    private function products(string $question): ?string
    {
        $products = app(ProductSearch::class)->find($question, self::PRODUCTS);
        $title = 'Products that may fit the question:';
        if ($products->isEmpty()) {
            $products = Product::query()->where('is_active', true)->orderByDesc('updated_at')->limit(self::PRODUCTS)->get();
            $title = 'Some of the products on sale (there may be more):';
        }

        return $products->isEmpty() ? null : $title."\n".$products->map(fn (Product $p) => '- '.$p->name
            .($p->sku ? " (code {$p->sku})" : '')
            .($p->price !== null ? ': '.number_format($p->effectivePrice(), 2).' '.$p->currency : '')
            .', '.$this->stock($p)
            .(trim((string) $p->description) !== '' ? '. '.mb_substr(trim((string) $p->description), 0, 200) : ''))->implode("\n");
    }

    private function stock(Product $p): string
    {
        return match (true) {
            ! ProductSearch::inStock($p) => 'out of stock',
            $p->stock !== null => $p->stock.' in stock',
            default => 'in stock',
        };
    }

    private function orders(string $contactId): string
    {
        $orders = Order::query()->with('items')->where('contact_id', $contactId)->latest()->limit(self::ORDERS)->get()
            ->map(fn (Order $o) => [$o->created_at, "{$o->reference()}: {$o->status}, {$o->payment_status}, ".number_format((float) $o->total_amount, 2)." {$o->currency}, "
                .$o->items->map(fn ($i) => $i->quantity.' x '.($i->name ?: $i->retailer_id))->implode(', ')]);
        $shopify = ShopifyOrder::query()->where('contact_id', $contactId)->latest()->limit(self::ORDERS)->get()
            ->map(fn (ShopifyOrder $o) => [$o->created_at, '#'.ltrim((string) $o->order_number, '#').': payment '.($o->financial_status ?: 'unknown').', '
                .($o->fulfillment_status ?: 'not shipped yet').', '.number_format((float) $o->total_price, 2)." {$o->currency}"
                .($o->order_status_url ? ", status page {$o->order_status_url}" : '')]);
        $lines = collect($orders->all())->concat($shopify->all())->sortByDesc(fn ($o) => $o[0])->take(self::ORDERS)
            ->map(fn ($o) => "- {$o[1]} (placed {$o[0]?->toDateString()})");

        return $lines->isEmpty()
            ? 'This customer has no orders on this number.'
            : "This customer's latest orders. Never say anything about orders that are not listed here:\n".$lines->implode("\n");
    }
}
