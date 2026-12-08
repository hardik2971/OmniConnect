<?php

namespace App\Services\Shopify;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\ShopifyOrder;
use Illuminate\Support\Facades\Log;

/**
 * The customer's tap on a COD Confirm/Cancel quick reply (port of shopify-cod.service.ts).
 * Tags the Shopify order and acknowledges in the chat. Runs in the message's tenant context.
 */
class ShopifyCodService
{
    public function __construct(private ShopifyService $shopify, private ShopifyMessageService $messages) {}

    /** cod_confirm:/cod_cancel: payload of a template button or interactive reply, if any. */
    public static function extractPayload(Message $message): ?string
    {
        $p = (array) ($message->payload ?? []);
        $candidates = [
            $p['button']['payload'] ?? null,
            $p['payload'] ?? null,
            $p['interactive']['button_reply']['id'] ?? null,
            $p['button_reply']['id'] ?? null,
            $p['id'] ?? null,
        ];
        foreach ($candidates as $c) {
            if (is_string($c) && preg_match(ShopifyConfig::COD_PAYLOAD_RE, $c)) {
                return $c;
            }
        }

        return null;
    }

    /** True when the message was a COD reply (handled), false otherwise. */
    public function handleReply(Message $message): bool
    {
        if ($message->direction !== 'inbound') {
            return false;
        }
        $payload = self::extractPayload($message);
        if (! $payload || ! preg_match(ShopifyConfig::COD_PAYLOAD_RE, $payload, $m)) {
            return false;
        }
        [, $action, $shopifyOrderId] = $m;

        $conversation = Conversation::query()->find($message->conversation_id);
        $order = ShopifyOrder::query()->where('shopify_order_id', $shopifyOrderId)->first();
        if (! $order || ! $conversation) {
            Log::warning('[Shopify COD] reply for unknown order', ['order' => $shopifyOrderId]);

            return true;
        }
        $label = $order->order_number ?: '#'.$order->shopify_order_id;

        if (in_array($order->cod_status, ['confirmed', 'cancelled'], true)) {
            $this->messages->sendText($conversation, "Your order {$label} is already marked as {$order->cod_status}. Thank you!");

            return true;
        }

        if ($action === 'confirm') {
            $this->shopify->addOrderTags($order->business_id, $order->shop_domain, $order->shopify_order_id, ['COD Confirmed']);
            $order->update(['cod_status' => 'confirmed']);
            $this->messages->sendText($conversation, "✅ Thank you! Your COD order {$label} is confirmed and will be processed.");
        } else {
            $this->shopify->addOrderTags($order->business_id, $order->shop_domain, $order->shopify_order_id, ['COD Cancelled']);
            $order->update(['cod_status' => 'cancelled']);
            $this->messages->sendText($conversation, "Your COD order {$label} has been cancelled. If this was a mistake, please reply and we'll help.");
        }

        return true;
    }
}
