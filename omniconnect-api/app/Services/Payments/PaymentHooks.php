<?php

namespace App\Services\Payments;

use Illuminate\Support\Facades\Log;

/**
 * Fan-out to other modules after a payment settles. Every target is optional and guarded,
 * so payments keep working when a module is absent:
 *  - B1  App\Services\Bot\BotEngine::resumePaymentSession(string $provider, string $paymentRequestId, string $branch): void
 *  - B2  App\Services\Rules\RuleEngine::runForPaymentReceived(string $businessId, string $contactId, ?string $conversationId, array $variables): void
 *  - D   App\Services\Connectors\ConnectorWebhookDispatcher::dispatch(string $businessId, string $event, array $payload): void
 */
class PaymentHooks
{
    /** @param string $provider razorpay|creem  @param string $branch paid|expired */
    public static function resumeBot(string $provider, string $paymentRequestId, string $branch): void
    {
        $class = 'App\Services\Bot\BotEngine';
        if (! class_exists($class) || ! method_exists($class, 'resumePaymentSession')) {
            return;
        }
        try {
            app($class)->resumePaymentSession($provider, $paymentRequestId, $branch);
        } catch (\Throwable $e) {
            Log::error('[payments] bot resume failed', ['request' => $paymentRequestId, 'error' => $e->getMessage()]);
        }
    }

    public static function paymentReceivedRules(string $businessId, string $contactId, ?string $conversationId, array $variables): void
    {
        $class = 'App\Services\Rules\RuleEngine';
        if (! class_exists($class) || ! method_exists($class, 'runForPaymentReceived')) {
            return;
        }
        try {
            app($class)->runForPaymentReceived($businessId, $contactId, $conversationId, $variables);
        } catch (\Throwable $e) {
            Log::error('[payments] payment-received rules failed', ['business' => $businessId, 'error' => $e->getMessage()]);
        }
    }

    public static function connectorEvent(string $businessId, string $event, array $payload): void
    {
        $class = 'App\Services\Connectors\ConnectorWebhookDispatcher';
        if (! class_exists($class)) {
            return;
        }
        try {
            app($class)->dispatch($businessId, $event, $payload);
        } catch (\Throwable $e) {
            Log::warning('[payments] connector webhook dispatch failed', ['business' => $businessId, 'error' => $e->getMessage()]);
        }
    }
}
