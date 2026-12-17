<?php

namespace App\Http\Controllers\Api\V1\Inbox;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\DiscountCode;
use App\Models\Message;
use App\Models\Product;
use App\Models\WhatsappFlow;
use App\Models\WoocommerceConnection;
use App\Services\Commerce\CheckoutSettingsService;
use App\Services\Commerce\DiscountService;
use App\Services\Inbox\MessageFormatter;
use App\Services\Inbox\OutboundMessageService;
use App\Services\Payments\PaymentsUtil;
use App\Services\WhatsAppFlows\FlowSendService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Sends a product or a WhatsApp form into an open chat. */
class ConversationShareController extends Controller
{
    public function __construct(private OutboundMessageService $outbound) {}

    public function product(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['product_id' => 'required|uuid', 'note' => 'nullable|string|max:500']);
        $c = Conversation::with('contact')->accessibleBy($request->user())->findOrFail($id);
        $product = Product::where('is_active', true)->findOrFail($data['product_id']);
        $note = trim((string) ($data['note'] ?? ''));
        $catalogId = Business::find($c->business_id)?->catalog_id;

        // In the connected catalog: WhatsApp's own product card. Otherwise the same details as a picture and text.
        if ($catalogId && $product->meta_synced_at) {
            $interactive = ['type' => 'product'] + ($note !== '' ? ['body' => ['text' => $note]] : [])
                + ['action' => ['catalog_id' => $catalogId, 'product_retailer_id' => $product->catalogRetailerId()]];

            return $this->sent($this->outbound->sendInteractive($c, $interactive, $request->user(), 'user'));
        }
        $price = $product->price !== null || $product->sale_price !== null ? trim(($product->currency ?: '').' '.number_format($product->effectivePrice(), 2)) : null;
        $link = $product->product_url ? "\n".$product->product_url : '';
        $text = mb_substr(implode("\n", array_filter([$note ?: null, '*'.$product->name.'*', $price, $product->description])), 0, 1024 - mb_strlen($link)).$link;

        return $this->sent(preg_match('#^https://#i', (string) $product->image_url)
            ? $this->outbound->sendMedia($c, 'image', $product->image_url, $text, $request->user())
            : $this->outbound->sendText($c, $text, $request->user()));
    }

    public function form(Request $request, string $id, FlowSendService $sender): JsonResponse
    {
        $data = $request->validate([
            'whatsapp_flow_id' => 'required|uuid', 'body' => 'required|string|max:1024',
            'button_text' => 'nullable|string|max:30', 'footer' => 'nullable|string|max:60',
        ]);
        $c = Conversation::with('contact')->accessibleBy($request->user())->findOrFail($id);
        $flow = WhatsappFlow::findOrFail($data['whatsapp_flow_id']);
        if ($flow->status !== WhatsappFlow::PUBLISHED || ! $flow->meta_flow_id) {
            throw ValidationException::withMessages(['whatsapp_flow_id' => 'Publish this form to WhatsApp before sending it.']);
        }

        return $this->sent($sender->send($c, $flow, $data, $request->user()));
    }

    /** Sends a promo code. On WhatsApp it is also kept for the customer's next order in this chat. */
    public function discount(Request $request, string $id, DiscountService $discounts): JsonResponse
    {
        $data = $request->validate(['discount_code_id' => 'required|uuid', 'note' => 'nullable|string|max:500']);
        $c = Conversation::with('contact')->accessibleBy($request->user())->findOrFail($id);
        $code = DiscountCode::findOrFail($data['discount_code_id']);
        if (! $code->is_active || $code->expires_at?->isPast()) {
            throw ValidationException::withMessages(['discount_code_id' => 'This code has ended. Pick another one.']);
        }
        $business = Business::find($c->business_id);
        $orders = $c->channel === 'whatsapp' && $business?->catalog_id;
        $store = $code->woocommerce_coupon_id ? WoocommerceConnection::query()->value('store_url') : null;
        $text = implode("\n", array_filter([
            trim((string) ($data['note'] ?? '')) ?: null,
            '🎁 '.ucfirst($code->label()).' with the code *'.$code->code.'*',
            $code->min_order_amount > 0 ? 'On orders of at least '.PaymentsUtil::formatAmount((float) $code->min_order_amount, $code->currency ?: app(CheckoutSettingsService::class)->storeCurrency()).'.' : null,
            $code->expires_at ? 'Valid until '.$code->expires_at->timezone($business?->timezone ?: 'UTC')->format('j M Y, H:i').'.' : null,
            $orders ? "Order here in WhatsApp and we'll take it off for you." : null,
            $store ? 'Use it at checkout on '.$store : null,
        ]));
        $message = $this->outbound->sendText($c, $text, $request->user());
        if ($orders && $message->status !== 'failed') {
            $discounts->holdFor($c, $code);
        }

        return $this->sent($message);
    }

    /** Sends the WhatsApp catalog: all of it, or up to 30 chosen products as a list. */
    public function catalog(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'body' => 'required|string|max:1024', 'footer' => 'nullable|string|max:60',
            'header' => 'nullable|string|max:60',
            'product_ids' => 'nullable|array|max:30', 'product_ids.*' => 'uuid',
        ]);
        $c = Conversation::with('contact')->accessibleBy($request->user())->findOrFail($id);
        $catalogId = Business::find($c->business_id)?->catalog_id;
        if ($c->channel !== 'whatsapp') {
            throw ValidationException::withMessages(['body' => 'The catalog can only be sent in a WhatsApp chat.']);
        }
        if (! $catalogId) {
            throw ValidationException::withMessages(['body' => 'Connect your WhatsApp catalog first, under Commerce, Catalog.']);
        }
        $interactive = ['body' => ['text' => $data['body']]] + (trim((string) ($data['footer'] ?? '')) !== '' ? ['footer' => ['text' => $data['footer']]] : []);
        if (empty($data['product_ids'])) {
            $interactive += ['type' => 'catalog_message', 'action' => ['name' => 'catalog_message']];
        } else {
            $ids = array_values(array_unique($data['product_ids']));
            $products = Product::query()->where('is_active', true)->whereNotNull('meta_synced_at')->whereIn('id', $ids)->get();
            if ($products->count() !== count($ids)) {
                throw ValidationException::withMessages(['product_ids' => 'Some of these products are not in your WhatsApp catalog yet. Sync them first.']);
            }
            $items = $products->map(fn (Product $p) => ['product_retailer_id' => $p->catalogRetailerId()])->values()->all();
            $interactive += count($items) === 1
                ? ['type' => 'product', 'action' => ['catalog_id' => $catalogId] + $items[0]]
                : ['type' => 'product_list', 'header' => ['type' => 'text', 'text' => trim((string) ($data['header'] ?? '')) ?: 'Our products'],
                    'action' => ['catalog_id' => $catalogId, 'sections' => [['title' => 'Products', 'product_items' => $items]]]];
        }

        return $this->sent($this->outbound->sendInteractive($c, $interactive, $request->user(), 'user'));
    }

    private function sent(Message $m): JsonResponse
    {
        return ApiResponse::created(app(MessageFormatter::class)->formatOne($m), $m->status === 'failed' ? ($m->error_message ?: 'WhatsApp rejected the message.') : 'Message sent');
    }
}
