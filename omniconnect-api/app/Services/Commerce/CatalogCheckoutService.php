<?php

namespace App\Services\Commerce;

use App\Models\Business;
use App\Models\CatalogCheckoutSetting;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Order;
use App\Services\Payments\PaymentMessenger;
use App\Services\Payments\PaymentsUtil;
use App\Services\WhatsApp\WhatsAppCloudService;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Catalog checkout orchestration: after an order is placed, ask the payment method (Pay online /
 * Cash on Delivery), collect the delivery address (WhatsApp Flow form, chatbot or text), then send
 * the payment request or confirm COD. Customer replies arrive through the inbound listener.
 * Methods run in the current Tenant context unless noted.
 */
class CatalogCheckoutService
{
    public function __construct(
        private CheckoutSettingsService $settings,
        private OrderService $orders,
        private PaymentMessenger $messenger,
    ) {}

    private static function firstName(Order $order): string
    {
        return preg_split('/\s+/', trim((string) $order->contact_name))[0] ?: 'there';
    }

    private function conversation(Order $order): ?Conversation
    {
        return $order->conversation_id ? Conversation::find($order->conversation_id) : null;
    }

    private function sendText(Order $order, string $text): bool
    {
        $conversation = $this->conversation($order);

        return $conversation && PaymentMessenger::canSend($conversation)
            && PaymentMessenger::delivered($this->messenger->sendText($conversation, $text));
    }

    /** @param array<int, array{id: string, title: string}> $buttons */
    private function sendButtons(Order $order, string $body, array $buttons): bool
    {
        $conversation = $this->conversation($order);
        if (! $conversation || ! PaymentMessenger::canSend($conversation)) {
            return false;
        }
        $interactive = [
            'type' => 'button',
            'body' => ['text' => $body],
            'action' => ['buttons' => array_map(fn ($b) => [
                'type' => 'reply', 'reply' => ['id' => $b['id'], 'title' => mb_substr($b['title'], 0, 20)],
            ], array_slice($buttons, 0, 3))],
        ];

        return PaymentMessenger::delivered($this->messenger->sendInteractive($conversation, $interactive));
    }

    // ── Address WhatsApp Flow ─────────────────────────────────────────

    /** Flow JSON (Meta Flow v6.0) for the built-in delivery-address form. */
    public static function defaultAddressFlowJson(): array
    {
        $field = fn (string $name, string $label, string $type = 'TextInput', array $extra = []) => array_merge(
            ['type' => $type, 'name' => $name, 'label' => $label, 'required' => true], $extra
        );

        return [
            'version' => '6.0',
            'screens' => [[
                'id' => 'DELIVERY_ADDRESS',
                'title' => 'Delivery address',
                'terminal' => true,
                'data' => (object) [],
                'layout' => [
                    'type' => 'SingleColumnLayout',
                    'children' => [[
                        'type' => 'Form',
                        'name' => 'address_form',
                        'children' => [
                            $field('full_name', 'Full name'),
                            $field('phone', 'Phone number', 'TextInput', ['input-type' => 'phone']),
                            $field('address', 'Full address', 'TextArea'),
                            $field('city', 'City'),
                            $field('pincode', 'Pincode', 'TextInput', ['input-type' => 'number']),
                            [
                                'type' => 'Footer',
                                'label' => 'Submit',
                                'on-click-action' => [
                                    'name' => 'complete',
                                    'payload' => [
                                        'full_name' => '${form.full_name}', 'phone' => '${form.phone}',
                                        'address' => '${form.address}', 'city' => '${form.city}', 'pincode' => '${form.pincode}',
                                    ],
                                ],
                            ],
                        ],
                    ]],
                ],
            ]],
        ];
    }

    public function addressFlowStatus(): array
    {
        $row = $this->settings->row();

        return [
            'exists' => (bool) $row?->default_address_flow_meta_id,
            'published' => $row?->default_address_flow_status === 'published',
            'flow_id' => $row?->default_address_flow_meta_id,
            'name' => CommerceConstants::DEFAULT_ADDRESS_FLOW_NAME,
        ];
    }

    /** Create (if missing) + publish the default address Flow on the business's WABA. */
    public function provisionAddressFlow(Business $business): array
    {
        if (! $business->waba_id || ! $business->isChannelConnected()) {
            return ['published' => false, 'error' => 'Connect a WhatsApp number first.'];
        }
        $row = $this->settings->row() ?? new CatalogCheckoutSetting(CommerceConstants::CHECKOUT_SETTINGS_DEFAULTS);
        $wa = app(WhatsAppCloudService::class);
        try {
            if (! $row->default_address_flow_meta_id) {
                $res = $wa->graph($business, 'POST', $business->waba_id.'/flows', [
                    'name' => CommerceConstants::DEFAULT_ADDRESS_FLOW_NAME,
                    'categories' => ['SHOPPING'],
                    'flow_json' => json_encode(self::defaultAddressFlowJson()),
                    'publish' => true,
                ]);
                $body = $res['response'] ?? $res; // graph() returns the decoded Graph body
                $id = $body['id'] ?? null;
                if (! $id) {
                    return ['published' => false, 'error' => 'Meta did not return a flow id.'];
                }
                $errors = $body['validation_errors'] ?? [];
                $row->fill([
                    'default_address_flow_meta_id' => $id,
                    'default_address_flow_status' => $errors ? 'draft' : 'published',
                ])->save();
                if ($errors) {
                    return ['published' => false, 'error' => (string) ($errors[0]['message'] ?? 'Flow validation failed.')];
                }
            } elseif ($row->default_address_flow_status !== 'published') {
                $wa->graph($business, 'POST', $row->default_address_flow_meta_id.'/publish');
                $row->fill(['default_address_flow_status' => 'published'])->save();
            }
        } catch (\Throwable $e) {
            return ['published' => false, 'error' => $e->getMessage()];
        }

        return ['published' => true];
    }

    /** Meta flow id + entry screen: the merchant's custom flow (core whatsapp_flows table) or the default. */
    private function resolveAddressFlow(array $s): ?array
    {
        if ($s['address_flow_id'] && Schema::hasTable('whatsapp_flows')) {
            $flow = DB::table('whatsapp_flows')->where('business_id', Tenant::id())->where('id', $s['address_flow_id'])->first();
            if ($flow && ! empty($flow->meta_flow_id)) {
                return ['id' => $flow->meta_flow_id, 'screen' => $flow->meta_entry_screen_id ?? null];
            }
        }
        $row = $this->settings->row();
        if ($row?->default_address_flow_meta_id && $row->default_address_flow_status === 'published') {
            return ['id' => $row->default_address_flow_meta_id, 'screen' => 'DELIVERY_ADDRESS'];
        }

        return null;
    }

    private function sendAddressFlow(Order $order, array $s): bool
    {
        $conversation = $this->conversation($order);
        $flow = $this->resolveAddressFlow($s);
        if (! $conversation || ! $flow || ! PaymentMessenger::canSend($conversation)) {
            return false;
        }
        $parameters = [
            'flow_message_version' => '3',
            'flow_token' => 'co_addr:'.$order->id,
            'flow_id' => $flow['id'],
            'flow_cta' => 'Add address',
            'flow_action' => 'navigate',
        ];
        if ($flow['screen']) {
            $parameters['flow_action_payload'] = ['screen' => $flow['screen']];
        }

        return PaymentMessenger::delivered($this->messenger->sendInteractive($conversation, [
            'type' => 'flow',
            'body' => ['text' => 'Please share your delivery address for order '.$order->reference().' so we can ship it.'],
            'action' => ['name' => 'flow', 'parameters' => $parameters],
        ]));
    }

    // ── Checkout state machine ───────────────────────────────────────

    private function needsAddress(Order $order, array $s): bool
    {
        return $s['collect_address'] && ! $order->shipping_address;
    }

    private function askAddress(Order $order, array $s): void
    {
        $botEngine = 'App\\Services\\Bot\\BotEngine';
        if ($s['address_capture_method'] === CommerceConstants::ADDRESS_CHATBOT && $s['address_bot_flow_id']
            && class_exists($botEngine) && ($conversation = $this->conversation($order))) {
            try {
                if (app($botEngine)->startSession($conversation, $s['address_bot_flow_id'])) {
                    $order->forceFill(['checkout_state' => CommerceConstants::CHECKOUT_AWAITING_CHATBOT_ADDRESS])->save();

                    return;
                }
            } catch (\Throwable $e) {
                Log::warning('[checkout] address chatbot start failed', ['order' => $order->id, 'error' => $e->getMessage()]);
            }
        }
        $sent = ($s['address_capture_method'] !== CommerceConstants::ADDRESS_TEXT && $this->sendAddressFlow($order, $s))
            || $this->sendText($order, 'Hi '.self::firstName($order).', please share your delivery address for order '.$order->reference()
                ." 📍\n\nReply with your full name and complete address (including pincode) so we can ship it to you.");
        if ($sent) {
            $order->forceFill(['checkout_state' => CommerceConstants::CHECKOUT_AWAITING_ADDRESS])->save();
        }
    }

    private function finalizePayment(Order $order): void
    {
        if ($order->payment_method === CommerceConstants::METHOD_ONLINE) {
            $result = $this->orders->createPaymentRequest($order->id);
            if (! $result['ok']) {
                Log::warning('[checkout] payment request failed', ['order' => $order->id, 'error' => $result['error'] ?? null]);
            }
        } elseif ($order->payment_method === CommerceConstants::METHOD_COD) {
            $this->sendText($order, '✅ Thank you, '.self::firstName($order).'! Your Cash on Delivery order '.$order->reference()
                ." is confirmed.\n\nWe're getting it ready for dispatch and will keep you updated right here.");
        }
    }

    private function proceedAfterMethod(Order $order, array $s): void
    {
        if ($this->needsAddress($order, $s)) {
            $this->askAddress($order, $s);

            return;
        }
        $this->finalizePayment($order);
    }

    public function startCheckout(Order $order, array $s): void
    {
        $total = (float) $order->total_amount;
        // The discount covers everything: there is nothing to pay, only an address to collect.
        if ($total <= 0 && (float) $order->discount_amount > 0) {
            if ($this->needsAddress($order, $s)) {
                $this->askAddress($order, $s);

                return;
            }
            $order->forceFill(['payment_status' => CommerceConstants::PAYMENT_PAID, 'paid_at' => now()])->save();
            $this->sendText($order, '✅ Thank you, '.self::firstName($order).'! Your order '.$order->reference()." is confirmed. There's nothing to pay.");

            return;
        }
        $codAllowed = $s['cod_enabled'] && (! $s['cod_max_amount'] || $total <= $s['cod_max_amount']);
        $ref = $order->reference();
        $amount = PaymentsUtil::formatAmount($total, $order->currency ?: 'INR');
        $name = self::firstName($order);

        if ($s['online_enabled'] && $codAllowed) {
            $sent = $this->sendButtons($order, "Hi {$name}, how would you like to pay for your order {$ref}?\n\nOrder total: {$amount}\n\nChoose an option below 👇", [
                ['id' => 'co_pay:'.$order->id, 'title' => 'Pay online'],
                ['id' => 'co_cod:'.$order->id, 'title' => 'Cash on Delivery'],
            ]);
            if ($sent) {
                $order->forceFill(['checkout_state' => CommerceConstants::CHECKOUT_AWAITING_PAYMENT])->save();
            }
        } elseif ($s['online_enabled']) {
            $order->forceFill(['payment_method' => CommerceConstants::METHOD_ONLINE])->save();
            $this->proceedAfterMethod($order, $s);
        } elseif ($codAllowed) {
            if ($s['cod_confirmation_required']) {
                $sent = $this->sendButtons($order, "Hi {$name}, please confirm your Cash on Delivery order {$ref}.\n\nOrder total: {$amount}\n\nTap Confirm to place it, or Cancel.", [
                    ['id' => 'co_cod:'.$order->id, 'title' => 'Confirm order'],
                    ['id' => 'co_cancel:'.$order->id, 'title' => 'Cancel'],
                ]);
                if ($sent) {
                    $order->forceFill(['checkout_state' => CommerceConstants::CHECKOUT_AWAITING_PAYMENT])->save();
                }
            } else {
                $order->forceFill(['payment_method' => CommerceConstants::METHOD_COD])->save();
                $this->proceedAfterMethod($order, $s);
            }
        }
    }

    /** Run checkout for a freshly placed order (only when auto-collect is on). */
    public function handleOrderCheckout(Order $order): void
    {
        try {
            if ($order->payment_status === CommerceConstants::PAYMENT_PAID) {
                return;
            }
            $s = $this->settings->get();
            if (! $s['auto_send_payment_link']) {
                if ($order->checkout_state === CommerceConstants::CHECKOUT_AWAITING_CONFIRMATION) {
                    $order->forceFill(['checkout_state' => null])->save();
                }

                return;
            }
            // Template confirmation pending delivery → resumeGated / the flush command sends the step.
            if ($order->confirmation_message_id && $order->checkout_state === CommerceConstants::CHECKOUT_AWAITING_CONFIRMATION) {
                return;
            }
            $this->startCheckout($order, $s);
        } catch (\Throwable $e) {
            Log::warning('[checkout] handleOrderCheckout failed', ['order' => $order->id, 'error' => $e->getMessage()]);
        }
    }

    /** Release a gated checkout once its order_placed confirmation is delivered/read (system context). */
    public function resumeGated(string $messageId): void
    {
        $order = Order::withoutGlobalScopes()->where('confirmation_message_id', $messageId)
            ->where('checkout_state', CommerceConstants::CHECKOUT_AWAITING_CONFIRMATION)->first();
        if (! $order) {
            return;
        }
        Tenant::run($order->business_id, fn () => $this->claimAndStart($order));
    }

    private function claimAndStart(Order $order): void
    {
        $claimed = Order::whereKey($order->id)->where('checkout_state', CommerceConstants::CHECKOUT_AWAITING_CONFIRMATION)
            ->update(['checkout_state' => null, 'updated_at' => now()]);
        if ($claimed === 0) {
            return;
        }
        $order->refresh();
        try {
            $s = $this->settings->get();
            if ($s['auto_send_payment_link']) {
                $this->startCheckout($order, $s);
            }
        } catch (\Throwable $e) {
            Log::warning('[checkout] resume gated checkout failed', ['order' => $order->id, 'error' => $e->getMessage()]);
        }
    }

    /** Timeout fallback for the delivery gate + chatbot-address sweep (system context, scheduler). */
    public function flushStaleGated(int $olderThanSecs = CommerceConstants::ORDER_GATE_FALLBACK_SECS): int
    {
        $stale = Order::withoutGlobalScopes()->where('checkout_state', CommerceConstants::CHECKOUT_AWAITING_CONFIRMATION)
            ->where('updated_at', '<', now()->subSeconds($olderThanSecs))
            ->orderBy('updated_at')->limit(CommerceConstants::STALE_GATE_FLUSH_BATCH)->get();
        foreach ($stale as $order) {
            Tenant::run($order->business_id, fn () => $this->claimAndStart($order));
        }
        $waitingBot = Order::withoutGlobalScopes()->where('checkout_state', CommerceConstants::CHECKOUT_AWAITING_CHATBOT_ADDRESS)
            ->whereNotNull('conversation_id')->limit(CommerceConstants::STALE_GATE_FLUSH_BATCH)->get();
        foreach ($waitingBot as $order) {
            Tenant::run($order->business_id, fn () => $this->captureChatbotAddress($order->conversation_id));
        }

        return $stale->count();
    }

    private function afterAddressSaved(Order $order): void
    {
        $this->sendText($order, '✅ Thanks '.self::firstName($order).", we've saved your delivery address.");
        if ($order->payment_method) {
            $this->finalizePayment($order);
        } else {
            $this->startCheckout($order, $this->settings->get());
        }
    }

    /** Save the address collected by the address chatbot once its session has completed. */
    public function captureChatbotAddress(string $conversationId): bool
    {
        $order = Order::where('conversation_id', $conversationId)
            ->where('checkout_state', CommerceConstants::CHECKOUT_AWAITING_CHATBOT_ADDRESS)->latest()->first();
        $model = 'App\\Models\\ConversationBotSession';
        if (! $order || ! class_exists($model)) {
            return false;
        }
        $session = $model::where('conversation_id', $conversationId)->latest('updated_at')->first();
        if (! $session || $session->status !== 'completed') {
            return false;
        }
        $address = collect((array) ($session->variables ?? []))
            ->filter(fn ($v, $k) => is_string($v) && trim($v) !== '' && ! str_starts_with((string) $k, '__'))
            ->map(fn ($v) => trim($v))->implode(', ');
        try {
            $order->forceFill(['shipping_address' => $address ?: null, 'checkout_state' => null])->save();
            $this->afterAddressSaved($order);
        } catch (\Throwable $e) {
            Log::warning('[checkout] chatbot address capture failed', ['order' => $order->id, 'error' => $e->getMessage()]);
        }

        return true;
    }

    /** Button payload / id of an inbound reply (template quick-reply or interactive button). */
    public static function buttonPayload(Message $message): string
    {
        $p = (array) ($message->payload ?? []);

        return (string) (data_get($p, 'button.payload') ?? data_get($p, 'interactive.button_reply.id')
            ?? data_get($p, 'button_reply.id') ?? data_get($p, 'payload') ?? '');
    }

    public static function flowResponseJson(Message $message): ?string
    {
        $p = (array) ($message->payload ?? []);
        $json = data_get($p, 'interactive.nfm_reply.response_json') ?? data_get($p, 'nfm_reply.response_json');

        return is_string($json) ? $json : null;
    }

    /**
     * Side-effect-free check other inbound automations (rules / bot / AI) can use to skip a
     * message that checkout will consume: a checkout button tap, an address-flow submission, or a
     * text reply while an order on this conversation awaits a typed address.
     */
    public static function isCheckoutReply(Message $message): bool
    {
        if ($message->direction !== 'inbound') {
            return false;
        }
        if ($message->type === 'order' || preg_match('/^co_(pay|cod|cancel):/', self::buttonPayload($message))) {
            return true;
        }
        $json = self::flowResponseJson($message);
        if ($json && str_contains($json, 'co_addr:')) {
            return true;
        }
        if (DiscountService::typedCode($message)) {
            return true;
        }

        return $message->type === 'text' && Order::withoutGlobalScopes()->where('business_id', $message->business_id)
            ->where('conversation_id', $message->conversation_id)
            ->where('checkout_state', CommerceConstants::CHECKOUT_AWAITING_ADDRESS)->exists();
    }

    public function processButtonReply(Message $message): bool
    {
        if (! preg_match('/^co_(pay|cod|cancel):(.+)$/', self::buttonPayload($message), $m)) {
            return false;
        }
        $order = Order::find($m[2]);
        if (! $order) {
            return false;
        }
        try {
            $s = $this->settings->get();
            if ($m[1] === 'pay' || $m[1] === 'cod') {
                $order->forceFill([
                    'payment_method' => $m[1] === 'pay' ? CommerceConstants::METHOD_ONLINE : CommerceConstants::METHOD_COD,
                    'checkout_state' => null,
                ])->save();
                $this->proceedAfterMethod($order, $s);
            } else {
                $order->forceFill(['checkout_state' => null])->save();
                $this->orders->updateStatus($order->id, CommerceConstants::ORDER_CANCELLED);
            }
        } catch (\Throwable $e) {
            Log::warning('[checkout] button reply failed', ['order' => $order->id, 'error' => $e->getMessage()]);
        }

        return true;
    }

    public function processAddressReply(Message $message): bool
    {
        $text = trim((string) $message->text);
        if ($message->type !== 'text' || $text === '') {
            return false;
        }
        $order = Order::where('conversation_id', $message->conversation_id)
            ->where('checkout_state', CommerceConstants::CHECKOUT_AWAITING_ADDRESS)->latest()->first();
        if (! $order) {
            return false;
        }
        try {
            $order->forceFill(['shipping_address' => $text, 'checkout_state' => null])->save();
            $this->afterAddressSaved($order);
        } catch (\Throwable $e) {
            Log::warning('[checkout] address capture failed', ['order' => $order->id, 'error' => $e->getMessage()]);
        }

        return true;
    }

    public function processFlowSubmission(Message $message): bool
    {
        $parsed = json_decode((string) self::flowResponseJson($message), true);
        if (! is_array($parsed) || ! preg_match('/^co_addr:(.+)$/', (string) ($parsed['flow_token'] ?? ''), $m)) {
            return false;
        }
        $order = Order::find($m[1]);
        if (! $order) {
            return false;
        }
        unset($parsed['flow_token']);
        $address = collect($parsed)->filter(fn ($v) => is_string($v) && trim($v) !== '')->map(fn ($v) => trim($v))->implode(', ');
        try {
            $order->forceFill(['shipping_address' => $address ?: null, 'checkout_state' => null])->save();
            $this->afterAddressSaved($order);
        } catch (\Throwable $e) {
            Log::warning('[checkout] flow address capture failed', ['order' => $order->id, 'error' => $e->getMessage()]);
        }

        return true;
    }
}
