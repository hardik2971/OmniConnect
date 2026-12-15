<?php

namespace App\Services\Shopify;

use App\Jobs\Shopify\ProcessAbandonedCartJob;
use App\Models\ShopifyAbandonedCheckout;
use App\Models\ShopifyConnection;
use App\Services\Bot\BotEngine;
use Illuminate\Support\Facades\Log;

/**
 * Abandoned-checkout tracking + the delayed recovery message (port of
 * shopify-abandoned-cart.service.ts; the RabbitMQ delayed exchange became a delayed queued
 * job). Tenant context required except where noted.
 */
class ShopifyAbandonedCartService
{
    private const OPTED_OUT_STATES = ['unsubscribed', 'redacted'];

    public function __construct(
        private ShopifySettingsService $settings,
        private ShopifyAutomationService $automation,
        private ShopifyMessageService $messages,
        private ShopifyAddonService $addon,
    ) {}

    public static function joinName(?string $first, ?string $last): string
    {
        return trim(implode(' ', array_filter([trim((string) $first), trim((string) $last)], fn ($s) => $s !== '')));
    }

    public static function addressName(?array $addr): string
    {
        if (! $addr) {
            return '';
        }

        return self::joinName($addr['first_name'] ?? null, $addr['last_name'] ?? null) ?: trim((string) ($addr['name'] ?? ''));
    }

    private function consentStates(array $c): array
    {
        return array_map(fn ($s) => strtolower((string) $s), [
            $c['customer']['sms_marketing_consent']['state'] ?? '',
            $c['customer']['email_marketing_consent']['state'] ?? '',
        ]);
    }

    /** true/false = opted out or not; null = no customer on the payload to tell. */
    private function marketingOptOut(array $c): ?bool
    {
        if (empty($c['customer'])) {
            return null;
        }

        return (bool) array_intersect($this->consentStates($c), self::OPTED_OUT_STATES);
    }

    /** Recovery is MARKETING: only an explicit opt-in counts as consent. */
    private function marketingConsent(array $c): ?bool
    {
        $flags = [$c['buyer_accepts_marketing'] ?? null, $c['buyer_accepts_sms_marketing'] ?? null];
        if (in_array('subscribed', $this->consentStates($c), true) || in_array(true, $flags, true)) {
            return true;
        }
        if (empty($c['customer']) && $flags[0] === null && $flags[1] === null) {
            return null;
        }

        return false;
    }

    /** checkouts/create|update — upsert the checkout and schedule the recovery job once. */
    public function handleCheckoutUpsert(string $businessId, string $shopDomain, array $checkout): void
    {
        $token = (string) ($checkout['token'] ?? '');
        if ($token === '' || ! empty($checkout['completed_at'])) {
            return;
        }
        $optedOut = $this->marketingOptOut($checkout);
        $consent = $this->marketingConsent($checkout);

        $values = [
            'shop_domain' => $shopDomain,
            'checkout_id' => isset($checkout['id']) ? (string) $checkout['id'] : null,
            'customer_name' => self::addressName($checkout['billing_address'] ?? null)
                ?: self::addressName($checkout['shipping_address'] ?? null)
                ?: self::joinName($checkout['customer']['first_name'] ?? null, $checkout['customer']['last_name'] ?? null)
                ?: 'there',
            'customer_phone' => ShopifyPhone::resolveCustomerPhone($checkout),
            'email' => $checkout['email'] ?? null,
            'currency' => $checkout['currency'] ?? null,
            'total_price' => is_numeric($checkout['total_price'] ?? null) ? $checkout['total_price'] : null,
            'recovery_url' => $checkout['abandoned_checkout_url'] ?? null,
            'line_items' => array_map(fn ($li) => [
                'title' => $li['title'] ?? $li['name'] ?? null,
                'quantity' => $li['quantity'] ?? 1,
                'price' => $li['price'] ?? null,
            ], $checkout['line_items'] ?? []),
        ];
        if (isset($checkout['customer']['id'])) {
            $values['shopify_customer_id'] = (string) $checkout['customer']['id'];
        }
        if ($optedOut !== null) {
            $values['marketing_opted_out'] = $optedOut;
        }
        if ($consent !== null) {
            $values['marketing_consent'] = $consent;
        }

        $row = ShopifyAbandonedCheckout::query()->where('checkout_token', $token)->first();
        if ($row) {
            if ($row->status !== 'pending') {
                return; // flow finished — stop refreshing
            }
            $row->update($values);
        } else {
            $row = ShopifyAbandonedCheckout::create($values + ['checkout_token' => $token, 'status' => 'pending', 'job_scheduled' => false]);
        }

        if (! $row->job_scheduled && $row->customer_phone && $row->recovery_url) {
            $settings = $this->settings->get();
            if (! $settings['abandoned_cart_enabled']) {
                Log::info('[Shopify abandoned-cart] not scheduled — recovery disabled', ['checkout_id' => $row->id]);

                return;
            }
            $delay = (int) $settings['abandoned_cart_delay_minutes'];
            ProcessAbandonedCartJob::dispatch($businessId, $row->id)->delay(now()->addMinutes($delay));
            $row->update(['job_scheduled' => true, 'scheduled_for' => now()->addMinutes($delay)]);
            Log::info('[Shopify abandoned-cart] recovery scheduled', ['checkout_id' => $row->id, 'delay_minutes' => $delay]);
        }
    }

    /** orders/create — the originating checkout converted: the pending job will skip it. */
    public function markCompletedByOrder(array $order): void
    {
        $token = (string) ($order['checkout_token'] ?? '');
        if ($token === '') {
            return;
        }
        ShopifyAbandonedCheckout::query()->where('checkout_token', $token)
            ->whereIn('status', ['pending', 'processing'])
            ->update(['status' => 'completed']);
    }

    /** Worker entry point (runs inside Tenant::run). Claims pending → processing, sends once. */
    public function processJob(string $checkoutId): void
    {
        $claimed = ShopifyAbandonedCheckout::query()->where('id', $checkoutId)->where('status', 'pending')
            ->update(['status' => 'processing']);
        if (! $claimed) {
            Log::info('[Shopify abandoned-cart] not claimable (converted / already handled)', ['checkout_id' => $checkoutId]);

            return;
        }
        $row = ShopifyAbandonedCheckout::query()->find($checkoutId);
        if (! $row) {
            return;
        }
        $cancel = function (string $reason, array $extra = []) use ($row) {
            $row->update(['status' => 'cancelled'] + $extra);
            Log::info("[Shopify abandoned-cart] skipped — {$reason}", ['checkout_id' => $row->id]);
        };

        try {
            $connected = ShopifyConnection::withoutGlobalScope('business')
                ->where('shop_domain', $row->shop_domain)->where('business_id', $row->business_id)->exists();
            if (! $connected) {
                $cancel('store no longer connected');

                return;
            }
            if (! $this->settings->get()['abandoned_cart_enabled']) {
                $cancel('recovery disabled');

                return;
            }
            if (! $this->addon->hasAutomationsAccess($row->business_id)) {
                $cancel('Shopify automations not active');

                return;
            }
            if (! $row->customer_phone) {
                $cancel('no phone');

                return;
            }
            if ($row->marketing_opted_out) {
                $cancel('buyer opted out of marketing in Shopify');

                return;
            }
            if ($row->marketing_consent !== true) {
                $cancel('buyer has not consented to marketing in Shopify');

                return;
            }
            $contact = $this->messages->findOrCreateContact($row->customer_phone, $row->customer_name, true);
            if (! $contact) {
                $cancel('unusable phone');

                return;
            }
            if (! $contact->allow_campaign) {
                $cancel('contact opted out of campaigns', ['contact_id' => $contact->id]);

                return;
            }

            $name = $this->messages->resolveDisplayName($row->customer_phone, $row->customer_name);
            $ctx = [
                'customer_name' => $name,
                'recovery_url' => (string) $row->recovery_url,
                'order_total' => trim(implode(' ', array_filter([(string) $row->currency, (string) $row->total_price]))),
                'currency' => (string) $row->currency,
            ];
            if (app(BotEngine::class)->startForAbandonedCheckout($contact, $ctx)) {
                $row->update(['status' => 'recovered', 'recovery_sent_at' => now(), 'contact_id' => $contact->id]);

                return;
            }
            $send = $this->automation->resolveSend('abandoned_cart', $ctx);
            $res = $this->messages->sendTemplate($row->customer_phone, $name, $send['template_name'], $send['body_vars']);
            if ($res['ok']) {
                $row->update(['status' => 'recovered', 'recovery_sent_at' => now(), 'contact_id' => $res['contact_id'] ?? $contact->id]);
            } else {
                $row->update(['status' => 'failed', 'contact_id' => $contact->id]);
                Log::warning('[Shopify abandoned-cart] recovery not sent', ['checkout_id' => $row->id, 'error' => $res['error']]);
            }
        } catch (\Throwable $e) {
            $row->update(['status' => 'failed']);
            Log::error('[Shopify abandoned-cart] job failed', ['checkout_id' => $row->id, 'error' => $e->getMessage()]);
        }
    }
}
