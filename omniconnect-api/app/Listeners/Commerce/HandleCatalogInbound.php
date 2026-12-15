<?php

namespace App\Listeners\Commerce;

use App\Events\Domain\InboundMessageReceived;
use App\Models\Message;
use App\Services\Commerce\CatalogCheckoutService;
use App\Services\Commerce\DiscountService;
use App\Services\Commerce\OrderService;
use App\Support\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;

/**
 * Commerce side of an inbound WhatsApp message: a catalog `order` message becomes an Order
 * (+ auto-checkout); checkout button taps, typed addresses, address-Flow submissions and a
 * finished address chatbot advance the checkout state machine.
 */
class HandleCatalogInbound implements ShouldQueue
{
    public function handle(InboundMessageReceived $event): void
    {
        $messageId = $event->message->id;
        $businessId = $event->message->business_id;
        if (! $messageId || ! $businessId) {
            return;
        }

        Tenant::run($businessId, function () use ($messageId) {
            $message = Message::find($messageId);
            if (! $message || $message->direction !== 'inbound') {
                return;
            }
            $checkout = app(CatalogCheckoutService::class);
            try {
                if ($message->type === 'order') {
                    $order = app(OrderService::class)->recordFromMessage($message);
                    if ($order && $order->wasRecentlyCreated) {
                        $checkout->handleOrderCheckout($order->refresh());
                    }

                    return;
                }
                if ($checkout->processButtonReply($message)) {
                    return;
                }
                if ($message->type === 'interactive' && $checkout->processFlowSubmission($message)) {
                    return;
                }
                // Before the address step: a customer asked for their address may type a code instead.
                if (app(DiscountService::class)->handleTyped($message)) {
                    return;
                }
                if ($checkout->processAddressReply($message)) {
                    return;
                }
                // The address chatbot may just have completed on this message.
                $checkout->captureChatbotAddress($message->conversation_id);
            } catch (\Throwable $e) {
                Log::error('[commerce] inbound handling failed', ['message' => $messageId, 'error' => $e->getMessage()]);
            }
        });
    }
}
