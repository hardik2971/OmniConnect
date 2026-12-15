<?php

namespace App\Services\Commerce;

use App\Models\Business;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\CreemPaymentRequest;
use App\Models\DiscountCode;
use App\Models\Message;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\RazorpayPaymentRequest;
use App\Services\Payments\CreemConstants;
use App\Services\Payments\CreemPaymentRequestService;
use App\Services\Payments\CreemPaymentService;
use App\Services\Payments\CreemReconcileService;
use App\Services\Payments\PaymentConstants;
use App\Services\Payments\PaymentMessenger;
use App\Services\Payments\PaymentsUtil;
use App\Services\Payments\RazorpayPaymentRequestService;
use App\Services\Payments\RazorpayPaymentService;
use App\Services\Payments\RazorpayReconcileService;
use App\Services\WhatsApp\WhatsAppCloudService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * WhatsApp catalog orders: record inbound orders, fulfilment status changes (with notification
 * automations), payment collection through Razorpay or Creem, refunds and COD.
 * All methods run in the current Tenant context.
 */
class OrderService
{
    public const WITH = ['items', 'paymentRequest:id,kind,status,amount_paise,image_url,short_url,expires_at,paid_at',
        'creemPaymentRequest:id,kind,status,amount_cents,currency,image_url,checkout_url,expires_at,paid_at'];

    public function __construct(
        private CatalogAutomationService $automation,
        private CheckoutSettingsService $checkoutSettings,
    ) {}

    /** retailer_id => [name, image] from the business's Meta catalog, falling back to local products by SKU. */
    private function productDetails(Business $business, array $retailerIds): array
    {
        $map = [];
        $local = Product::where(fn ($q) => $q->whereIn('retailer_id', $retailerIds)->orWhereIn('sku', $retailerIds)->orWhereIn('id', array_filter($retailerIds, fn ($r) => Str::isUuid($r))))
            ->get(['id', 'sku', 'retailer_id', 'name', 'image_url']);
        foreach ($local as $p) {
            $map[$p->catalogRetailerId()] = ['name' => $p->name, 'image' => $p->image_url];
            if ($p->sku) {
                $map[$p->sku] ??= ['name' => $p->name, 'image' => $p->image_url];
            }
        }
        if ($business->catalog_id && count($map) < count($retailerIds)) {
            try {
                $res = app(WhatsAppCloudService::class)->graph($business, 'GET', $business->catalog_id.'/products', [
                    'fields' => 'retailer_id,name,image_url', 'limit' => 100,
                ]);
                foreach (($res['response'] ?? $res)['data'] ?? [] as $row) {
                    if (! empty($row['retailer_id']) && ! isset($map[$row['retailer_id']])) {
                        $map[$row['retailer_id']] = ['name' => $row['name'] ?? '', 'image' => $row['image_url'] ?? null];
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('[order] catalog product lookup failed', ['error' => $e->getMessage()]);
            }
        }

        return $map;
    }

    /** The order part of an inbound `order` message payload (payload.order or payload itself). */
    public static function orderPayload(Message $message): ?array
    {
        $payload = (array) ($message->payload ?? []);
        $order = $payload['order'] ?? $payload;

        return is_array($order) && isset($order['product_items']) && is_array($order['product_items']) ? $order : null;
    }

    /** Persist a catalog order from an inbound `order` message. Idempotent on the message wamid. */
    public function recordFromMessage(Message $message): ?Order
    {
        $orderData = self::orderPayload($message);
        if (! $orderData) {
            return null;
        }
        if ($message->wamid && ($existing = Order::where('wamid', $message->wamid)->first())) {
            return $existing;
        }
        $message->loadMissing('conversation');
        $conversation = $message->conversation;
        $contact = $conversation ? Contact::find($conversation->contact_id) : null;
        $business = Business::find($message->business_id);

        $retailerIds = array_values(array_filter(array_map(fn ($p) => (string) ($p['product_retailer_id'] ?? ''), $orderData['product_items'])));
        $details = $business ? $this->productDetails($business, $retailerIds) : [];

        $items = array_map(fn ($p) => [
            'retailer_id' => (string) ($p['product_retailer_id'] ?? ''),
            'name' => ($details[$p['product_retailer_id'] ?? '']['name'] ?? null) ?: null,
            'quantity' => (int) ($p['quantity'] ?? 0),
            'price' => (float) ($p['item_price'] ?? 0),
            'currency' => (string) ($p['currency'] ?? ''),
        ], $orderData['product_items']);
        $total = array_reduce($items, fn ($sum, $i) => $sum + $i['price'] * $i['quantity'], 0.0);

        $order = DB::transaction(function () use ($message, $conversation, $contact, $orderData, $items, $total) {
            $order = Order::create([
                'conversation_id' => $conversation?->id,
                'contact_id' => $contact?->id,
                'contact_name' => $contact?->name,
                'contact_phone' => $contact?->wa_id,
                'catalog_id' => $orderData['catalog_id'] ?? null,
                'total_amount' => $total,
                'currency' => $items[0]['currency'] ?? null ?: null,
                'note' => $orderData['text'] ?? null,
                'status' => CommerceConstants::ORDER_PENDING,
                'payment_status' => CommerceConstants::PAYMENT_UNPAID,
                'source' => CommerceConstants::SOURCE_WHATSAPP,
                'wamid' => $message->wamid,
                'ordered_at' => now(),
            ]);
            foreach ($items as $item) {
                OrderItem::create($item + ['order_id' => $order->id]);
            }

            return $order;
        });

        app(DiscountService::class)->applyHeld($order, $conversation);

        // Attach an order card to the inbound message so the inbox renders it.
        $payload = (array) ($message->payload ?? []);
        $payload['catalog'] = [
            'kind' => 'order',
            'order_id' => $order->id,
            'items' => array_map(fn ($i) => [
                'name' => $i['name'], 'quantity' => $i['quantity'], 'price' => $i['price'], 'currency' => $i['currency'],
                'image' => $details[$i['retailer_id']]['image'] ?? null,
            ], $items),
            'total' => (float) $order->total_amount,
            'currency' => $order->currency,
        ] + ($order->discount_code ? ['discount_code' => $order->discount_code, 'discount' => (float) $order->discount_amount] : []);
        Message::whereKey($message->id)->update(['payload' => json_encode($payload)]);

        // Confirm to the customer. A TEMPLATE confirmation arms the delivery gate so the payment
        // prompt always lands after it (see CatalogCheckoutService::resumeGated).
        $placed = $this->notify($order, 'order_placed');
        if ($placed['message_id']) {
            $order->forceFill([
                'confirmation_message_id' => $placed['message_id'],
                'checkout_state' => CommerceConstants::CHECKOUT_AWAITING_CONFIRMATION,
            ])->save();
        }

        return $order;
    }

    private function fallbackText(Order $order, string $eventKey, string $ref, string $amount): string
    {
        $suffix = $order->contact_name ? ", {$order->contact_name}" : '';
        $name = $order->contact_name ?: 'there';

        return match ($eventKey) {
            'order_placed' => "🛒 Thanks{$suffix}! We've received your order {$ref} ({$amount}). We'll keep you posted right here.",
            'payment_link' => "Hi {$name}! Here's the payment link for your order {$ref} ({$amount}):\n{$order->payment_link_url}\nComplete the payment to confirm your order.",
            'payment_qr' => "Hi {$name}! Scan this QR code with any UPI app to pay {$amount} for your order {$ref}. Complete the payment to confirm your order.",
            'payment_received' => "✅ Payment received — thank you{$suffix}!\nYour order {$ref} ({$amount}) is confirmed. We'll process it shortly.",
            'order_processing' => "📦 Your order {$ref} is now being prepared. We'll let you know when it's on the way.",
            'order_completed' => "🚚 Your order {$ref} is complete and on its way! Thank you for shopping with us.",
            'order_cancelled' => "Your order {$ref} has been cancelled. If this wasn't expected, reply here and we'll help.",
            'refund' => "↩️ Your refund of {$amount} for order {$ref} has been processed. It will be credited back to your original payment method within a few business days.",
            default => '',
        };
    }

    /** Fire a catalog-order automation for an order event (best-effort). */
    public function notify(Order $order, string $eventKey): array
    {
        $ref = $order->reference();
        $currency = strtoupper($order->currency ?: 'INR');
        $amount = PaymentsUtil::formatAmount((float) $order->total_amount, $currency);
        $name = $order->contact_name ?: 'Customer';
        try {
            return $this->automation->notify($eventKey, [
                'ctx' => [
                    'customer_name' => $name, 'order_number' => $ref, 'order_total' => $amount,
                    'currency' => $currency, 'payment_url' => (string) $order->payment_link_url,
                ],
                'conversation_id' => $order->conversation_id,
                'contact_id' => $order->contact_id,
                'fallback_text' => $this->fallbackText($order, $eventKey, $ref, $amount),
            ]);
        } catch (\Throwable $e) {
            Log::warning('[order] event notification failed', ['order' => $order->id, 'event' => $eventKey, 'error' => $e->getMessage()]);

            return ['sent' => false, 'message_id' => null, 'via' => null];
        }
    }

    /**
     * Record an order the merchant adds by hand (phone / walk-in / chat). Items come from the local
     * catalog: price = sale price if set, else price. $data: contact_id, items[{product_id, quantity}],
     * shipping_amount?, note?, shipping_address?, status?, payment_status?, payment_method?, notify?.
     */
    public function createManual(array $data): array
    {
        $contact = Contact::find($data['contact_id']);
        if (! $contact) {
            return ['ok' => false, 'error' => 'Contact not found.', 'status' => 404];
        }
        $qty = [];
        foreach ($data['items'] as $line) {
            $qty[$line['product_id']] = ($qty[$line['product_id']] ?? 0) + (int) $line['quantity'];
        }
        $products = Product::whereIn('id', array_keys($qty))->get()->keyBy('id');
        if ($products->count() !== count($qty)) {
            return ['ok' => false, 'error' => 'One or more products were not found in your catalog.', 'status' => 422];
        }
        $storeCurrency = $this->checkoutSettings->storeCurrency();
        $currencies = $products->map(fn (Product $p) => strtoupper($p->currency ?: $storeCurrency))->unique()->values();
        if ($currencies->count() > 1) {
            return ['ok' => false, 'error' => 'All items in an order must use the same currency.', 'status' => 422];
        }
        $currency = $currencies->first() ?? $storeCurrency;
        $items = [];
        foreach ($qty as $productId => $quantity) {
            $p = $products[$productId];
            $items[] = [
                'retailer_id' => mb_substr($p->catalogRetailerId(), 0, 64), 'name' => $p->name,
                'quantity' => $quantity, 'price' => $p->effectivePrice(), 'currency' => $currency,
            ];
        }
        $shipping = isset($data['shipping_amount']) ? max(0, (float) $data['shipping_amount']) : 0.0;
        $subtotal = array_reduce($items, fn ($sum, $i) => $sum + $i['price'] * $i['quantity'], 0.0);
        $conversation = Conversation::where('contact_id', $contact->id)->orderByDesc('updated_at')->first();
        $paymentStatus = $data['payment_status'] ?? CommerceConstants::PAYMENT_UNPAID;
        $problem = null;

        $order = DB::transaction(function () use ($data, $contact, $conversation, $items, $subtotal, $shipping, $currency, $paymentStatus, $products, $qty, &$problem) {
            $discount = 0.0;
            $code = null;
            if (trim((string) ($data['discount_code'] ?? '')) !== '') {
                $code = DiscountCode::where('code', DiscountService::normalize($data['discount_code']))->lockForUpdate()->first();
                $problem = $code ? app(DiscountService::class)->problem($code, $subtotal, $currency, $contact->id) : 'There is no such code.';
                if ($problem) {
                    return null;
                }
                $discount = DiscountService::amount($code, $subtotal);
            }
            $order = Order::create([
                'discount_code_id' => $code?->id,
                'discount_code' => $code?->code,
                'discount_amount' => $code ? $discount : null,
                'conversation_id' => $conversation?->id,
                'contact_id' => $contact->id,
                'contact_name' => $contact->name,
                'contact_phone' => $contact->wa_id ?: trim(($contact->country_code ?? '').($contact->phone ?? '')) ?: null,
                'total_amount' => round($subtotal - $discount + $shipping, 2),
                'shipping_amount' => $shipping > 0 ? $shipping : null,
                'currency' => $currency,
                'note' => $data['note'] ?? null,
                'shipping_address' => $data['shipping_address'] ?? null,
                'status' => $data['status'] ?? CommerceConstants::ORDER_PENDING,
                'source' => CommerceConstants::SOURCE_MANUAL,
                'payment_status' => $paymentStatus,
                'payment_method' => $data['payment_method'] ?? null,
                'paid_at' => $paymentStatus === CommerceConstants::PAYMENT_PAID ? now() : null,
                'ordered_at' => now(),
            ]);
            foreach ($items as $item) {
                OrderItem::create($item + ['order_id' => $order->id]);
            }
            // Tracked stock goes down by what was ordered (never below zero).
            foreach ($qty as $productId => $quantity) {
                $p = $products[$productId];
                if ($p->stock !== null) {
                    $left = max(0, $p->stock - $quantity);
                    $p->forceFill(['stock' => $left, 'availability' => $left > 0 ? 'in_stock' : 'out_of_stock'])->save();
                }
            }

            return $order;
        });

        if (! $order) {
            return ['ok' => false, 'error' => $problem, 'status' => 422];
        }

        $sent = ! empty($data['notify']) ? $this->notify($order, 'order_placed')['sent'] : false;

        return ['ok' => true, 'order' => Order::with(self::WITH)->find($order->id), 'sent' => $sent];
    }

    /** Mark an UNPAID order paid exactly once and notify the customer. */
    public function markOrderPaid(Order $order, ?string $paymentId, ?string $provider = null): void
    {
        $claimed = Order::whereKey($order->id)->where('payment_status', CommerceConstants::PAYMENT_UNPAID)->update([
            'payment_status' => CommerceConstants::PAYMENT_PAID,
            'payment_method' => CommerceConstants::METHOD_ONLINE,
            'paid_at' => now(),
            'payment_reference' => $paymentId,
            'payment_provider' => $order->payment_provider ?: $provider,
            'updated_at' => now(),
        ]);
        if ($claimed === 0) {
            return;
        }
        $order->refresh();
        $this->notify($order, 'payment_received');
    }

    private function filtered(array $filters): Builder
    {
        $q = Order::query()->with(self::WITH);
        if (! empty($filters['status']) && in_array($filters['status'], CommerceConstants::ORDER_STATUSES, true)) {
            $q->where('status', $filters['status']);
        }
        if (! empty($filters['payment_status'])) {
            $q->where('payment_status', $filters['payment_status']);
        }
        if (($search = trim((string) ($filters['search'] ?? ''))) !== '') {
            $q->where(fn ($w) => $w->where('contact_name', 'like', "%{$search}%")->orWhere('contact_phone', 'like', "%{$search}%"));
        }
        $sort = in_array($filters['sort'] ?? null, ['created_at', 'total_amount', 'status', 'ordered_at'], true) ? $filters['sort'] : 'created_at';

        return $q->orderBy($sort, strtolower((string) ($filters['order'] ?? '')) === 'asc' ? 'asc' : 'desc');
    }

    public function paginate(array $filters, int $perPage): LengthAwarePaginator
    {
        $page = $this->filtered($filters)->paginate($perPage);
        // Reconcile unpaid orders whose payment request may have been paid (webhook missed).
        try {
            $this->syncUnpaid(collect($page->items()));
        } catch (\Throwable $e) {
            Log::warning('[order] list reconcile failed', ['error' => $e->getMessage()]);
        }

        return $page;
    }

    public function export(array $filters)
    {
        return $this->filtered($filters)->get();
    }

    /** CSV text for an export. */
    public static function toCsv(iterable $orders): string
    {
        $fh = fopen('php://temp', 'r+');
        fputcsv($fh, ['order_id', 'reference', 'ordered_at', 'contact_name', 'contact_phone', 'items', 'total_amount', 'currency', 'status', 'payment_status', 'payment_method', 'payment_reference', 'shipping_address', 'discount_code', 'discount_amount']);
        foreach ($orders as $o) {
            $items = collect($o->items)->map(fn ($i) => ($i->name ?: $i->retailer_id).' x'.$i->quantity)->implode('; ');
            fputcsv($fh, [$o->id, $o->reference(), optional($o->ordered_at ?? $o->created_at)->toIso8601String(), $o->contact_name, $o->contact_phone,
                $items, $o->total_amount, $o->currency, $o->status, $o->payment_status, $o->payment_method, $o->payment_reference, $o->shipping_address, $o->discount_code, $o->discount_amount]);
        }
        rewind($fh);
        $csv = stream_get_contents($fh);
        fclose($fh);

        return (string) $csv;
    }

    /** Re-check the active payment requests behind unpaid orders (bounded). */
    public function syncUnpaid($orders): void
    {
        $unpaid = collect($orders)->filter(fn ($o) => $o->payment_status === CommerceConstants::PAYMENT_UNPAID)->take(20);
        $rzIds = $unpaid->pluck('payment_request_id')->filter()->values();
        if ($rzIds->isNotEmpty()) {
            app(RazorpayReconcileService::class)->reconcile(
                RazorpayPaymentRequest::whereIn('id', $rzIds)->where('status', PaymentConstants::STATUS_ACTIVE)->get()
            );
        }
        $crIds = $unpaid->pluck('creem_payment_request_id')->filter()->values();
        if ($crIds->isNotEmpty()) {
            app(CreemReconcileService::class)->reconcile(
                CreemPaymentRequest::whereIn('id', $crIds)->where('status', PaymentConstants::STATUS_ACTIVE)->get()
            );
        }
    }

    public function refreshPayment(string $orderId): ?Order
    {
        $order = Order::find($orderId);
        if (! $order) {
            return null;
        }
        $this->syncUnpaid([$order]);

        return Order::with(self::WITH)->find($orderId);
    }

    public function updateStatus(string $orderId, string $status): ?Order
    {
        $order = Order::find($orderId);
        if (! $order) {
            return null;
        }
        $changed = $order->status !== $status;
        $order->forceFill(['status' => $status])->save();
        if ($changed && ($eventKey = CommerceConstants::STATUS_EVENT_KEY[$status] ?? null)) {
            $this->notify($order, $eventKey);
        }

        return Order::with(self::WITH)->find($orderId);
    }

    /**
     * Create (or reuse) the payment request collecting an order — QR or link per the checkout
     * setting unless $kind is given — on the order's provider, and send it to the customer.
     *
     * @return array{ok: bool, order?: Order, sent?: bool, error?: string}
     */
    public function createPaymentRequest(string $orderId, ?string $kind = null): array
    {
        $order = Order::find($orderId);
        if (! $order) {
            return ['ok' => false, 'error' => 'Order not found.', 'status' => 404];
        }
        if ($order->payment_status === CommerceConstants::PAYMENT_PAID) {
            return ['ok' => false, 'error' => 'This order is already paid.'];
        }
        $settings = $this->checkoutSettings->get();
        $provider = $order->payment_provider ?: $settings['online_payment_provider'];
        if (! $order->payment_provider) {
            $order->forceFill(['payment_provider' => $provider])->save();
        }
        $amount = (float) $order->total_amount;
        if ($amount <= 0) {
            return ['ok' => false, 'error' => 'This order has no payable amount.'];
        }
        $wantedKind = $kind ?: ($settings['online_collection_method'] === CommerceConstants::COLLECTION_QR_CODE
            ? PaymentConstants::KIND_QR_CODE : PaymentConstants::KIND_PAYMENT_LINK);
        $ref = $order->reference();
        $businessName = Business::find($order->business_id)?->name ?: 'our store';
        $expiresAt = $settings['payment_link_expiry_hours'] ? now()->addHours($settings['payment_link_expiry_hours']) : null;
        $conversation = $order->conversation_id ? $order->conversation()->first() : null;

        if ($provider === CommerceConstants::PROVIDER_CREEM) {
            if (! PaymentMessenger::canSend($conversation)) {
                return ['ok' => false, 'error' => CreemConstants::WINDOW_CLOSED_MESSAGE];
            }
            $service = app(CreemPaymentRequestService::class);
            $request = $order->creem_payment_request_id ? CreemPaymentRequest::find($order->creem_payment_request_id) : null;
            if ($request && ($request->status !== PaymentConstants::STATUS_ACTIVE || $request->kind !== $wantedKind)) {
                $request = null;
            }
            if (! $request) {
                $result = $service->create($order->business_id, [
                    'kind' => $wantedKind, 'amount_cents' => PaymentsUtil::toMinor($amount),
                    'description' => "Order {$ref} – {$businessName}", 'expires_at' => $expiresAt,
                    'source' => PaymentConstants::SOURCE_ORDER, 'order_id' => $order->id,
                    'contact_id' => $order->contact_id, 'conversation_id' => $order->conversation_id,
                ]);
                if (! $result['ok']) {
                    return $result;
                }
                $request = $result['request'];
                $order->forceFill(['creem_payment_request_id' => $request->id, 'payment_link_url' => $request->checkout_url])->save();
            }
            $sent = $conversation && PaymentMessenger::delivered($service->sendToConversation($request, $conversation));

            return ['ok' => true, 'order' => Order::with(self::WITH)->find($order->id), 'sent' => $sent];
        }

        // Razorpay. A QR is always a session message, so it is not worth creating one the customer can't see.
        if ($wantedKind === PaymentConstants::KIND_QR_CODE && ! PaymentMessenger::canSend($conversation)) {
            return ['ok' => false, 'error' => PaymentConstants::WINDOW_CLOSED_MESSAGE];
        }
        $service = app(RazorpayPaymentRequestService::class);
        $request = $order->payment_request_id ? RazorpayPaymentRequest::find($order->payment_request_id) : null;
        if ($request && ($request->status !== PaymentConstants::STATUS_ACTIVE || $request->kind !== $wantedKind)) {
            $request = null;
        }
        if (! $request) {
            $contact = $order->contact_id ? Contact::find($order->contact_id) : null;
            $result = $service->create($order->business_id, [
                'kind' => $wantedKind, 'amount_paise' => PaymentsUtil::toMinor($amount),
                'currency' => strtoupper($order->currency ?: 'INR'),
                'description' => "Order {$ref} – {$businessName}", 'expires_at' => $expiresAt,
                'source' => PaymentConstants::SOURCE_ORDER, 'order_id' => $order->id,
                'contact_id' => $order->contact_id, 'conversation_id' => $order->conversation_id,
                'customer' => [
                    'name' => $order->contact_name ?: 'Customer',
                    'contact' => RazorpayPaymentRequestService::contactPhone($contact)
                        ?? ($order->contact_phone ? '+'.PaymentsUtil::digitsOnly($order->contact_phone) : null),
                ],
            ]);
            if (! $result['ok']) {
                return $result;
            }
            $request = $result['request'];
            $order->forceFill([
                'payment_request_id' => $request->id,
                'payment_link_id' => $request->kind === PaymentConstants::KIND_PAYMENT_LINK ? $request->provider_id : null,
                'payment_link_url' => $request->short_url,
            ])->save();
        }

        $sent = false;
        if ($request->kind === PaymentConstants::KIND_PAYMENT_LINK) {
            $sent = $this->notify($order, 'payment_link')['sent'];
        } elseif ($conversation) {
            $text = $this->fallbackText($order, 'payment_qr', $ref, PaymentsUtil::formatAmount($amount, $order->currency ?: 'INR'));
            $sent = PaymentMessenger::delivered($service->sendToConversation($request, $conversation, $text));
        }

        return ['ok' => true, 'order' => Order::with(self::WITH)->find($order->id), 'sent' => $sent];
    }

    /** Refund a paid order through its provider; amount in major units (Creem: full only). */
    public function refund(string $orderId, ?float $amount = null): array
    {
        $order = Order::find($orderId);
        if (! $order) {
            return ['ok' => false, 'error' => 'Order not found.', 'status' => 404];
        }
        if ($order->payment_status === CommerceConstants::PAYMENT_REFUNDED) {
            return ['ok' => false, 'error' => 'This order is already refunded.'];
        }
        if ($order->payment_status !== CommerceConstants::PAYMENT_PAID) {
            return ['ok' => false, 'error' => 'Only paid orders can be refunded.'];
        }
        if ($order->payment_method === CommerceConstants::METHOD_COD) {
            return ['ok' => false, 'error' => 'Cash on Delivery orders are refunded outside the payment gateway.'];
        }
        if (! $order->payment_reference) {
            return ['ok' => false, 'error' => 'No payment reference is available to refund.'];
        }

        if ($order->payment_provider === CommerceConstants::PROVIDER_CREEM) {
            if ($amount && $amount > 0) {
                return ['ok' => false, 'error' => CreemConstants::PARTIAL_REFUND_MESSAGE];
            }
            $res = app(CreemPaymentService::class)->refund($order->business_id, $order->payment_reference);
            if (! $res['ok']) {
                return $res;
            }
            $order->forceFill(['payment_status' => CommerceConstants::PAYMENT_REFUNDED, 'refund_id' => $res['refund_id'], 'refunded_at' => now()])->save();
        } else {
            $paise = $amount && $amount > 0 ? PaymentsUtil::toMinor($amount) : null;
            $res = app(RazorpayPaymentService::class)->refund($order->business_id, $order->payment_reference, $paise);
            if (! $res['ok']) {
                return $res;
            }
            $payment = $res['payment'] ?? null;
            $full = ! $payment || $payment->refunded_amount_paise >= $payment->amount_paise;
            $order->forceFill(array_merge(
                $full ? ['payment_status' => CommerceConstants::PAYMENT_REFUNDED] : [],
                ['refund_id' => $res['refund_id'] ?? null, 'refunded_at' => now()]
            ))->save();
        }
        $this->notify($order, 'refund');

        return ['ok' => true, 'order' => Order::with(self::WITH)->find($order->id)];
    }

    public function markCodCollected(string $orderId): array
    {
        $order = Order::find($orderId);
        if (! $order) {
            return ['ok' => false, 'error' => 'Order not found.', 'status' => 404];
        }
        if ($order->payment_status === CommerceConstants::PAYMENT_PAID) {
            return ['ok' => false, 'error' => 'This order is already paid.'];
        }
        if ($order->payment_status === CommerceConstants::PAYMENT_REFUNDED) {
            return ['ok' => false, 'error' => 'This order has been refunded.'];
        }
        $order->forceFill([
            'payment_status' => CommerceConstants::PAYMENT_PAID,
            'payment_method' => CommerceConstants::METHOD_COD,
            'paid_at' => now(),
        ])->save();
        $this->notify($order, 'payment_received');

        return ['ok' => true, 'order' => Order::with(self::WITH)->find($order->id)];
    }
}
