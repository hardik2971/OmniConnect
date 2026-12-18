<?php

namespace App\Services\Commerce;

use App\Models\Conversation;
use App\Models\DiscountCode;
use App\Models\Message;
use App\Models\Order;
use App\Models\User;
use App\Services\Payments\PaymentMessenger;
use App\Services\Payments\PaymentsUtil;
use App\Services\Shopify\ShopifyDiscountService;
use App\Services\WooCommerce\WooCommerceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Promo codes: create them, check them and take them off an order. A code sent to a customer, or typed by
 * them, waits on the conversation and is used on their next WhatsApp order. Runs in the current Tenant context.
 */
class DiscountService
{
    public const CODE_PATTERN = '/^[A-Z0-9][A-Z0-9-]{3,31}$/';

    /** Words customers type for other reasons: a code must never swallow them. */
    private const RESERVED = ['STOP', 'START', 'HELP', 'HELLO', 'MENU', 'ORDER', 'CANCEL', 'CONFIRM', 'AGENT', 'UNSUBSCRIBE'];

    public function __construct(private CheckoutSettingsService $settings, private PaymentMessenger $messenger) {}

    public static function normalize(?string $code): string
    {
        return strtoupper(trim((string) $code));
    }

    public static function isReserved(string $code): bool
    {
        return in_array(self::normalize($code), self::RESERVED, true);
    }

    /** SAVE10-7KQ2 style. Letters and digits that look alike are left out. */
    private function generate(string $type, float $value): string
    {
        $alphabet = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
        $prefix = $type === DiscountCode::PERCENT ? 'SAVE'.(int) $value : 'SAVE';
        do {
            $tail = '';
            for ($i = 0; $i < 4; $i++) {
                $tail .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $code = $prefix.'-'.$tail;
        } while (DiscountCode::where('code', $code)->exists());

        return $code;
    }

    /** @param array $data validated: type, value, code?, currency?, valid_days?, expires_at?, min_order_amount?, max_uses?, once_per_customer? */
    public function create(array $data, User $user): DiscountCode
    {
        $fixed = $data['type'] === DiscountCode::FIXED;
        $code = DiscountCode::create([
            'code' => self::normalize($data['code'] ?? null) ?: $this->generate($data['type'], (float) $data['value']),
            'type' => $data['type'],
            'value' => $data['value'],
            'currency' => $fixed ? strtoupper($data['currency'] ?? '') ?: $this->settings->storeCurrency() : null,
            'min_order_amount' => $data['min_order_amount'] ?? null,
            'max_uses' => $data['max_uses'] ?? null,
            'once_per_customer' => $data['once_per_customer'] ?? true,
            'expires_at' => ! empty($data['valid_days']) ? now()->addDays((int) $data['valid_days']) : ($data['expires_at'] ?? null),
            'is_active' => true,
            'created_by' => $user->id,
        ]);
        app(WooCommerceService::class)->pushCoupon($code);
        app(ShopifyDiscountService::class)->push($code);

        return $code->refresh();
    }

    public function setActive(DiscountCode $code, bool $active): DiscountCode
    {
        $code->update(['is_active' => $active]);
        app(WooCommerceService::class)->pushCoupon($code);
        app(ShopifyDiscountService::class)->push($code);

        return $code->refresh();
    }

    public function delete(DiscountCode $code): void
    {
        // Each store first; once a store has dropped it, forget its id, so a failure in the next store
        // keeps the code here (still deletable) without pointing at a coupon that is gone.
        app(ShopifyDiscountService::class)->delete($code);
        if ($code->shopify_discount_id) {
            $code->forceFill(['shopify_discount_id' => null])->save();
        }
        app(WooCommerceService::class)->deleteCoupon($code);
        $code->delete();
    }

    /** Why this code can't be used at all right now, in words for the customer. Null = fine. */
    private function closed(DiscountCode $code, ?string $contactId): ?string
    {
        return match (true) {
            ! $code->is_active => "The code {$code->code} is no longer active.",
            (bool) $code->expires_at?->isPast() => "The code {$code->code} has expired.",
            $code->max_uses !== null && $code->uses()->count() >= $code->max_uses => "The code {$code->code} has been used up.",
            $code->once_per_customer && $contactId && $code->uses()->where('contact_id', $contactId)->exists() => "The code {$code->code} was already used once.",
            default => null,
        };
    }

    /** Why this code can't be used on an order of this size. Null = fine. */
    public function problem(DiscountCode $code, float $subtotal, ?string $currency, ?string $contactId): ?string
    {
        $currency = strtoupper($currency ?: $this->settings->storeCurrency());

        return $this->closed($code, $contactId) ?? match (true) {
            $code->type === DiscountCode::FIXED && strtoupper((string) $code->currency) !== $currency => "The code {$code->code} only works on orders in {$code->currency}.",
            $code->min_order_amount !== null && $subtotal < (float) $code->min_order_amount => "The code {$code->code} needs an order of at least ".PaymentsUtil::formatAmount((float) $code->min_order_amount, $currency).'.',
            default => null,
        };
    }

    /** What the code takes off. Never more than the items cost; shipping is not discounted. */
    public static function amount(DiscountCode $code, float $subtotal): float
    {
        $off = $code->type === DiscountCode::PERCENT ? $subtotal * (float) $code->value / 100 : (float) $code->value;

        return round(min($off, $subtotal), 2);
    }

    /**
     * Take a code off an order that has not been paid and has no payment request yet.
     *
     * @return string|null why it was not applied
     */
    public function applyToOrder(Order $order, DiscountCode $code): ?string
    {
        return DB::transaction(function () use ($order, $code) {
            // One order at a time per code, so "max uses" holds when two arrive together.
            $code = DiscountCode::whereKey($code->id)->lockForUpdate()->first();
            $order->refresh();
            if (! $code || ! self::isOpen($order)) {
                return 'This order can no longer be changed.';
            }
            $subtotal = $order->items()->get()->sum(fn ($i) => (float) $i->price * $i->quantity);
            if ($problem = $this->problem($code, $subtotal, $order->currency, $order->contact_id)) {
                return $problem;
            }
            $off = self::amount($code, $subtotal);
            $order->forceFill([
                'discount_code_id' => $code->id,
                'discount_code' => $code->code,
                'discount_amount' => $off,
                'total_amount' => round($subtotal - $off + (float) $order->shipping_amount, 2),
            ])->save();

            return null;
        });
    }

    private static function isOpen(Order $order): bool
    {
        return $order->status === CommerceConstants::ORDER_PENDING && $order->payment_status === CommerceConstants::PAYMENT_UNPAID
            && ! $order->discount_code && ! $order->payment_method && ! $order->payment_request_id && ! $order->creem_payment_request_id;
    }

    /** Keep a code for this customer's next order in this chat. */
    public function holdFor(Conversation $conversation, DiscountCode $code): void
    {
        $conversation->forceFill(['discount_code_id' => $code->id])->saveQuietly();
    }

    /** Use the code waiting on the conversation for an order that was just placed. */
    public function applyHeld(Order $order, ?Conversation $conversation): void
    {
        $code = $conversation?->discount_code_id ? DiscountCode::find($conversation->discount_code_id) : null;
        if (! $code) {
            return;
        }
        $problem = $this->applyToOrder($order, $code);
        // A code that needs a bigger order stays for the next one.
        if (! $problem || $this->closed($code, $order->contact_id)) {
            $conversation->forceFill(['discount_code_id' => null])->saveQuietly();
        }
        if ($problem) {
            Log::info('[discount] held code not applied', ['order' => $order->id, 'reason' => $problem]);
        }
    }

    /** The code a customer typed as their whole message, or null. No side effects. */
    public static function typedCode(Message $message): ?DiscountCode
    {
        $text = self::normalize($message->text);
        if ($message->type !== 'text' || $message->direction !== 'inbound' || ! preg_match(self::CODE_PATTERN, $text)) {
            return null;
        }
        $code = DiscountCode::withoutGlobalScopes()->where('business_id', $message->business_id)->where('code', $text)->first();

        // Website chats have no orders to take it off.
        return $code && Conversation::withoutGlobalScopes()->whereKey($message->conversation_id)->value('channel') === 'whatsapp' ? $code : null;
    }

    /** A customer typed a code: use it on their open order, or keep it for the next one, and say so. */
    public function handleTyped(Message $message): bool
    {
        $code = self::typedCode($message);
        $conversation = $code ? Conversation::find($message->conversation_id) : null;
        if (! $code || ! $conversation) {
            return false;
        }
        $order = Order::where('conversation_id', $conversation->id)->where('created_at', '>', now()->subDay())->latest()->first();
        if ($order && $order->discount_code === $code->code && $order->status !== CommerceConstants::ORDER_CANCELLED) {
            $reply = "The code {$code->code} is already on your order {$order->reference()}.";
        } elseif ($order && self::isOpen($order)) {
            $problem = $this->applyToOrder($order, $code);
            $order->refresh();
            $money = fn ($n) => PaymentsUtil::formatAmount((float) $n, $order->currency ?: $this->settings->storeCurrency());
            $reply = $problem ?? "✅ {$code->code} applied to your order {$order->reference()}. You save {$money($order->discount_amount)}. New total: {$money($order->total_amount)}.";
        } elseif (! $reply = $this->closed($code, $conversation->contact_id)) {
            $this->holdFor($conversation, $code);
            $reply = "✅ {$code->code} is saved ({$code->label()}). We'll take it off your next order here.";
        }
        if (PaymentMessenger::canSend($conversation)) {
            $this->messenger->sendText($conversation, $reply);
        }

        return true;
    }
}
