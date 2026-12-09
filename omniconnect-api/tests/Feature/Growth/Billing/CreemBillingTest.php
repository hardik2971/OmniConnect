<?php

namespace Tests\Feature\Growth\Billing;

use App\Models\BillingDetail;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Services\Subscriptions\EntitlementService;
use App\Services\Subscriptions\SubscriptionService;
use Database\Seeders\Growth\SubscriptionPlanSeeder;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Growth\GrowthTestCase;

/** Platform subscriptions billed through our own Creem account (customers outside India). */
class CreemBillingTest extends GrowthTestCase
{
    private const API = 'https://test-api.creem.io';

    private const SECRET = 'creem_whsec_test';

    protected function setUp(): void
    {
        parent::setUp();
        EntitlementService::flushSchemaCache();
        Http::preventStrayRequests();
        config([
            'services.creem.api_key' => 'creem_test_key',
            'services.creem.webhook_secret' => self::SECRET,
            'services.creem.product_monthly_usd' => 'prod_m_usd',
            'services.creem.product_annual_usd' => 'prod_a_usd',
            'services.creem.product_monthly_eur' => 'prod_m_eur',
            'services.creem.product_annual_eur' => 'prod_a_eur',
            'services.frontend_url' => 'https://app.example.test/',
        ]);
        $this->seed(SubscriptionPlanSeeder::class);
    }

    /** A US business with billing details, so it resolves to Creem. */
    private function creemTenant(): void
    {
        $this->createTenant(['owner'], ['phone_number' => '14155550100']);
        $this->inTenant(fn () => BillingDetail::create([
            'company_name' => 'Acme Inc', 'address_line1' => '1 Market St', 'city' => 'San Francisco', 'zip' => '94105',
            'state' => 'CA', 'country' => 'United States',
        ]));
    }

    private function creemSubscription(array $attrs = []): Subscription
    {
        return $this->inTenant(fn () => Subscription::create(array_merge([
            'plan_name' => 'pro', 'billing_cycle' => 'monthly', 'status' => 'created', 'provider' => 'creem',
            'currency' => 'USD', 'quantity' => 1, 'total_count' => 12,
        ], $attrs)));
    }

    /** A paid Creem subscription object, as GET /v1/subscriptions and the webhooks return it. */
    private function creemEntity(Subscription $sub, array $overrides = []): array
    {
        return array_merge([
            'id' => 'sub_creem_1',
            'status' => 'active',
            'product' => ['id' => 'prod_m_usd'],
            'customer' => ['id' => 'cust_1'],
            'last_transaction' => ['id' => 'tran_1', 'amount_paid' => 1099],
            'current_period_start_date' => now()->toIso8601String(),
            'current_period_end_date' => now()->addMonth()->toIso8601String(),
            'metadata' => ['billing_subscription_id' => $sub->id, 'waba_id' => $sub->business_id],
        ], $overrides);
    }

    private function postCreemWebhook(array $body, ?string $signature = null)
    {
        $raw = json_encode($body);
        $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json',
            'creem-signature' => $signature ?? hash_hmac('sha256', $raw, self::SECRET)];

        return $this->call('POST', '/api/v1/subscriptions/creem-webhook', [], [], [], $this->transformHeadersToServerVars($headers), $raw);
    }

    private function payments(): int
    {
        return SubscriptionPayment::withoutGlobalScopes()->count();
    }

    public function test_provider_is_creem_outside_india_and_only_when_configured(): void
    {
        $svc = app(SubscriptionService::class);
        $this->assertSame('creem', $svc->providerFor('United States', null, null));
        $this->assertSame('razorpay', $svc->providerFor('India', '14155550100', '1'));
        // No billing country: the WhatsApp number decides, then the owner's dial code.
        $this->assertSame('creem', $svc->providerFor(null, '+44 7700 900123', null));
        $this->assertSame('razorpay', $svc->providerFor(null, '919999999999', null));
        $this->assertSame('creem', $svc->providerFor(null, null, '+49'));
        $this->assertSame('razorpay', $svc->providerFor(null, null, null));

        config(['services.creem.api_key' => null]);
        $this->assertSame('razorpay', $svc->providerFor('United States', null, null));

        $this->creemTenant();
        config(['services.creem.api_key' => 'creem_test_key']);
        $this->getJson('/api/v1/billing/details', $this->authHeaders())->assertOk()->assertJsonPath('data.checkout_provider', 'creem');
    }

    public function test_create_opens_a_creem_checkout_in_the_chosen_currency(): void
    {
        $this->creemTenant();
        Http::fake([self::API.'/v1/checkouts' => Http::response(['id' => 'ch_1', 'checkout_url' => 'https://checkout.creem.io/ch_1'])]);

        $res = $this->postJson('/api/v1/subscriptions', ['plan_name' => 'pro', 'billing_cycle' => 'monthly', 'currency' => 'eur'], $this->authHeaders())
            ->assertOk()
            ->assertJsonPath('data.short_url', 'https://checkout.creem.io/ch_1')
            ->assertJsonPath('data.checkout.checkoutId', 'ch_1')
            ->assertJsonPath('data.subscription.provider', 'creem')
            ->assertJsonPath('data.subscription.currency', 'EUR')
            ->assertJsonPath('data.subscription.status', 'created');
        $subId = $res->json('data.subscription.id');

        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::API.'/v1/checkouts'
            && $r->hasHeader('x-api-key', 'creem_test_key')
            && $r->hasHeader('Idempotency-Key', 'billing-checkout-'.$subId)
            && $r['product_id'] === 'prod_m_eur'
            && $r['request_id'] === $subId
            && $r['success_url'] === 'https://app.example.test/billing/callback'
            && $r['metadata'] === ['billing_subscription_id' => $subId, 'waba_id' => $this->business->id]
            && $r['customer'] === ['email' => $this->user->email]);
        $this->assertSame('ch_1', Subscription::withoutGlobalScopes()->find($subId)->creem_checkout_id);

        // Without a currency the checkout is in USD; the abandoned EUR checkout is superseded.
        $this->postJson('/api/v1/subscriptions', ['plan_name' => 'pro', 'billing_cycle' => 'yearly'], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.subscription.currency', 'USD')->assertJsonPath('data.subscription.billing_cycle', 'annual');
        Http::assertSent(fn (HttpRequest $r) => $r['product_id'] === 'prod_a_usd');
        $this->assertSame('cancelled', Subscription::withoutGlobalScopes()->find($subId)->status);
    }

    public function test_create_fails_cleanly_without_a_product_or_when_creem_errors(): void
    {
        $this->creemTenant();

        SubscriptionPlan::findFor('pro', 'monthly')->update(['creem_product_id_eur' => null]);
        $this->postJson('/api/v1/subscriptions', ['plan_name' => 'pro', 'billing_cycle' => 'monthly', 'currency' => 'EUR'], $this->authHeaders())
            ->assertStatus(400)->assertJsonPath('message', 'This plan is not available in EUR yet.');

        Http::fake([self::API.'/v1/checkouts' => Http::sequence()
            ->push(['message' => 'upstream down'], 503)
            ->push(['id' => 'ch_2'])]);
        $this->postJson('/api/v1/subscriptions', ['plan_name' => 'pro', 'billing_cycle' => 'monthly'], $this->authHeaders())
            ->assertStatus(502)->assertJsonPath('success', false)->assertJsonPath('message', 'upstream down');

        $this->postJson('/api/v1/subscriptions', ['plan_name' => 'pro', 'billing_cycle' => 'monthly'], $this->authHeaders())
            ->assertStatus(502)->assertJsonPath('message', 'Creem returned no checkout URL.');

        // A failed checkout leaves no subscription row behind.
        $this->assertSame(0, Subscription::withoutGlobalScopes()->withTrashed()->count());
    }

    public function test_checkout_return_activates_from_creems_record_and_pays_once(): void
    {
        $this->creemTenant();
        $sub = $this->creemSubscription(['creem_checkout_id' => 'ch_1']);
        $entity = $this->creemEntity($sub);
        Http::fake([self::API.'/v1/subscriptions*' => Http::sequence()
            ->push(['status' => 'pending'] + $entity)
            ->push($entity)
            ->push($entity)]);

        $params = ['subscription_id' => 'sub_creem_1', 'checkout_id' => 'ch_1', 'request_id' => $sub->id];

        // Creem says unpaid → refused, nothing recorded.
        $this->postJson('/api/v1/subscriptions/verify-creem-payment', $params, $this->authHeaders())
            ->assertStatus(400)->assertJsonPath('message', 'This subscription has not been paid for yet.');
        $this->assertSame('created', $sub->refresh()->status);

        $this->postJson('/api/v1/subscriptions/verify-creem-payment', $params, $this->authHeaders())
            ->assertOk()->assertJsonPath('data.verified', true)->assertJsonPath('data.subscription.status', 'active');
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'GET' && $r->url() === self::API.'/v1/subscriptions?subscription_id=sub_creem_1');

        $sub->refresh();
        $this->assertSame('sub_creem_1', $sub->creem_subscription_id);
        $this->assertSame('cust_1', $sub->creem_customer_id);
        $this->assertTrue($sub->current_end->isFuture());
        $payment = SubscriptionPayment::withoutGlobalScopes()->sole();
        $this->assertSame('tran_1', $payment->creem_transaction_id);
        $this->assertSame(1099, (int) $payment->amount);
        $this->assertSame('USD', $payment->currency);

        // Returning twice does not record the transaction twice.
        $this->postJson('/api/v1/subscriptions/verify-creem-payment', $params, $this->authHeaders())->assertOk();
        $this->assertSame(1, $this->payments());

        $this->getJson('/api/v1/subscriptions/access', $this->authHeaders())->assertOk()->assertJsonPath('data.status', 'subscribed');
    }

    public function test_checkout_return_cannot_claim_another_businesses_subscription(): void
    {
        $this->creemTenant();
        $other = $this->creemSubscription();
        $this->creemTenant();

        $this->postJson('/api/v1/subscriptions/verify-creem-payment', ['subscription_id' => 'sub_creem_1', 'request_id' => $other->id], $this->authHeaders())
            ->assertStatus(404)->assertJsonPath('message', 'Subscription not found.');
        $this->postJson('/api/v1/subscriptions/verify-creem-payment', [], $this->authHeaders())->assertStatus(422);
        Http::assertNothingSent();
        $this->assertSame('created', $other->refresh()->status);
    }

    public function test_webhook_rejects_unsigned_and_unconfigured_deliveries(): void
    {
        $this->creemTenant();
        $sub = $this->creemSubscription();
        $body = ['id' => 'evt_x', 'eventType' => 'subscription.paid', 'object' => $this->creemEntity($sub)];

        $this->postCreemWebhook($body, 'deadbeef')->assertStatus(401)->assertJsonPath('success', false);
        $this->call('POST', '/api/v1/subscriptions/creem-webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode($body))
            ->assertStatus(401);
        // Signed with a different secret.
        $this->postCreemWebhook($body, hash_hmac('sha256', json_encode($body), 'other_secret'))->assertStatus(401);

        config(['services.creem.webhook_secret' => null]);
        $this->postCreemWebhook($body)->assertStatus(501);

        $this->assertSame('created', $sub->refresh()->status);
        $this->assertSame(0, $this->payments());
    }

    public function test_webhook_drives_the_subscription_lifecycle_and_ignores_replays(): void
    {
        $this->creemTenant();
        $sub = $this->creemSubscription();

        $paid = ['id' => 'evt_1', 'eventType' => 'subscription.paid', 'object' => $this->creemEntity($sub)];
        $this->postCreemWebhook($paid)->assertOk()->assertJsonPath('data.received', true);
        $sub->refresh();
        $this->assertSame('active', $sub->status);
        $this->assertSame('sub_creem_1', $sub->creem_subscription_id);
        $this->assertSame(1, $this->payments());

        // Renewal: found by Creem's subscription id alone, new transaction → second payment.
        $renewal = $this->creemEntity($sub, ['last_transaction' => ['id' => 'tran_2', 'amount_paid' => 1099], 'metadata' => null]);
        $this->postCreemWebhook(['id' => 'evt_2', 'eventType' => 'subscription.paid', 'object' => $renewal])->assertOk();
        $this->assertSame(2, $this->payments());

        $object = ['id' => 'sub_creem_1'];
        $this->postCreemWebhook(['id' => 'evt_3', 'eventType' => 'subscription.past_due', 'object' => $object])->assertOk();
        $this->assertSame('pending', $sub->refresh()->status);

        $this->postCreemWebhook(['id' => 'evt_4', 'eventType' => 'subscription.scheduled_cancel', 'object' => $object])->assertOk();
        $this->assertTrue($sub->refresh()->cancel_at_cycle_end);

        $end = now()->addDays(40)->startOfSecond();
        $this->postCreemWebhook(['id' => 'evt_5', 'eventType' => 'subscription.update', 'object' => $object + ['current_period_end_date' => $end->toIso8601String()]])->assertOk();
        $this->assertTrue($sub->refresh()->current_end->equalTo($end));

        $this->postCreemWebhook(['id' => 'evt_6', 'eventType' => 'subscription.canceled', 'object' => $object])->assertOk();
        $sub->refresh();
        $this->assertSame('cancelled', $sub->status);
        $this->assertFalse($sub->cancel_at_cycle_end);

        // Replaying an already-processed event changes nothing.
        $this->postCreemWebhook($paid)->assertOk();
        $this->assertSame('cancelled', $sub->refresh()->status);
        $this->assertSame(2, $this->payments());

        $this->postCreemWebhook(['id' => 'evt_7', 'eventType' => 'subscription.expired', 'object' => $object])->assertOk();
        $this->assertSame('expired', $sub->refresh()->status);
    }

    public function test_webhook_ignores_unknown_subscriptions_and_other_providers(): void
    {
        $this->creemTenant();
        $razorpay = $this->inTenant(fn () => Subscription::create([
            'plan_name' => 'pro', 'billing_cycle' => 'monthly', 'status' => 'created', 'provider' => 'razorpay', 'razorpay_subscription_id' => 'sub_rzp',
        ]));

        // Foreign events are acknowledged (200) so Creem stops retrying, but change nothing.
        $this->postCreemWebhook(['id' => 'evt_a', 'eventType' => 'subscription.paid', 'object' => ['id' => 'sub_unknown']])->assertOk();
        $this->postCreemWebhook(['id' => 'evt_b', 'eventType' => 'subscription.paid', 'object' => $this->creemEntity($razorpay)])->assertOk();
        $this->postCreemWebhook(['id' => 'evt_c', 'eventType' => 'checkout.completed', 'object' => ['id' => 'ch_1']])->assertOk();
        $this->postCreemWebhook(['object' => []])->assertOk();

        $this->assertSame('created', $razorpay->refresh()->status);
        $this->assertSame(0, $this->payments());
    }

    public function test_cancel_at_cycle_end_then_immediately_calls_creem(): void
    {
        $this->creemTenant();
        $sub = $this->creemSubscription(['status' => 'active', 'creem_subscription_id' => 'sub_creem_1']);
        Http::fake([self::API.'/v1/subscriptions/sub_creem_1/cancel' => Http::response(['id' => 'sub_creem_1'])]);

        $this->postJson('/api/v1/subscriptions/cancel', [], $this->authHeaders())->assertOk()
            ->assertJsonPath('data.cancel_at_cycle_end', true)->assertJsonPath('data.status', 'active');
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/cancel') && $r['mode'] === 'scheduled' && $r['onExecute'] === 'cancel');

        // Already scheduled → no second call to Creem.
        $this->postJson('/api/v1/subscriptions/cancel', [], $this->authHeaders())->assertOk();
        Http::assertSentCount(1);

        $this->postJson('/api/v1/subscriptions/cancel', ['cancel_at_cycle_end' => false], $this->authHeaders())->assertOk()
            ->assertJsonPath('data.status', 'cancelled');
        Http::assertSent(fn (HttpRequest $r) => $r['mode'] === 'immediate');
        $this->assertFalse($sub->refresh()->cancel_at_cycle_end);

        $this->postJson('/api/v1/subscriptions/cancel', [], $this->authHeaders())->assertStatus(404);
    }

    public function test_cycle_switch_is_held_until_period_end_then_applied_by_the_scheduler(): void
    {
        $this->creemTenant();
        $sub = $this->creemSubscription([
            'status' => 'active', 'creem_subscription_id' => 'sub_creem_1', 'current_end' => now()->addDays(10),
        ]);

        $this->postJson('/api/v1/subscriptions/change', ['plan_name' => 'pro', 'billing_cycle' => 'monthly'], $this->authHeaders())
            ->assertStatus(400)->assertJsonPath('message', 'You are already on this plan.');
        $this->postJson('/api/v1/subscriptions/change', ['plan_name' => 'pro', 'billing_cycle' => 'annual', 'currency' => 'EUR'], $this->authHeaders())
            ->assertStatus(400)->assertJsonPath('message', "The currency of an active plan can't be changed.");

        // Switching is only recorded; Creem is not charged until the paid period ends.
        $this->postJson('/api/v1/subscriptions/change', ['plan_name' => 'pro', 'billing_cycle' => 'annual'], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.short_url', null)->assertJsonPath('data.subscription.scheduled_billing_cycle', 'annual');
        $this->postJson('/api/v1/subscriptions/change', ['plan_name' => 'pro', 'billing_cycle' => 'annual'], $this->authHeaders())
            ->assertStatus(400);
        Http::assertNothingSent();

        // Period end is days away → the scheduler skips it.
        $this->artisan('subscriptions:apply-creem-switches')->assertSuccessful();
        Http::assertNothingSent();

        // Within the lead window → upgrade on Creem without proration.
        $periodEnd = now()->addMinutes(30);
        $sub->update(['current_end' => $periodEnd]);
        $live = $this->creemEntity($sub, ['current_period_end_date' => $periodEnd->toIso8601String()]);
        $upgraded = $this->creemEntity($sub, [
            'product' => ['id' => 'prod_a_usd'],
            'last_transaction' => ['id' => 'tran_up', 'amount_paid' => 10900],
            'current_period_end_date' => now()->addYear()->toIso8601String(),
        ]);
        Http::fake([
            self::API.'/v1/subscriptions/sub_creem_1/upgrade' => Http::response($upgraded),
            self::API.'/v1/subscriptions?*' => Http::response($live),
        ]);

        $this->artisan('subscriptions:apply-creem-switches')->assertSuccessful();
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/upgrade')
            && $r['product_id'] === 'prod_a_usd' && $r['update_behavior'] === 'proration-none');

        $sub->refresh();
        $this->assertSame('annual', $sub->billing_cycle);
        $this->assertSame(5, $sub->total_count);
        $this->assertNull($sub->scheduled_billing_cycle);
        $this->assertTrue($sub->current_end->greaterThan(now()->addMonths(11)));
        $this->assertSame(10900, (int) SubscriptionPayment::withoutGlobalScopes()->where('creem_transaction_id', 'tran_up')->value('amount'));

        // Yearly → monthly is refused.
        $this->postJson('/api/v1/subscriptions/change', ['plan_name' => 'pro', 'billing_cycle' => 'monthly'], $this->authHeaders())
            ->assertStatus(400)->assertJsonPath('message', "Switching from yearly to monthly isn't available. Cancel your plan — it stays active until the year ends — then choose Monthly.");
    }

    public function test_failed_upgrade_keeps_the_switch_scheduled_for_the_next_run(): void
    {
        $this->creemTenant();
        $sub = $this->creemSubscription([
            'status' => 'active', 'creem_subscription_id' => 'sub_creem_1',
            'current_end' => now()->addMinutes(10), 'scheduled_billing_cycle' => 'annual',
        ]);
        Http::fake([
            self::API.'/v1/subscriptions/sub_creem_1/upgrade' => Http::response(['message' => 'card declined'], 400),
            self::API.'/v1/subscriptions?*' => Http::response($this->creemEntity($sub, ['current_period_end_date' => now()->addMinutes(10)->toIso8601String()])),
        ]);

        $this->artisan('subscriptions:apply-creem-switches')->assertSuccessful();

        $sub->refresh();
        $this->assertSame('monthly', $sub->billing_cycle);
        $this->assertSame('annual', $sub->scheduled_billing_cycle);
    }

    public function test_customer_portal_link(): void
    {
        $this->creemTenant();
        $this->getJson('/api/v1/subscriptions/creem-portal', $this->authHeaders())->assertStatus(404);

        $this->creemSubscription(['status' => 'active', 'creem_customer_id' => 'cust_1']);
        Http::fake([self::API.'/v1/customers/billing' => Http::response(['customer_portal_link' => 'https://creem.io/portal/abc'])]);

        $this->getJson('/api/v1/subscriptions/creem-portal', $this->authHeaders())->assertOk()
            ->assertJsonPath('data.url', 'https://creem.io/portal/abc');
        Http::assertSent(fn (HttpRequest $r) => $r['customer_id'] === 'cust_1');
    }
}
