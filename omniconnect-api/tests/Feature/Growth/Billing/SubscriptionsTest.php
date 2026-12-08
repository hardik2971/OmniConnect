<?php

namespace Tests\Feature\Growth\Billing;

use App\Http\Middleware\EnsureEntitlement;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Services\Subscriptions\EntitlementService;
use App\Support\Tenant;
use Database\Seeders\Growth\SubscriptionPlanSeeder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Growth\GrowthTestCase;

class SubscriptionsTest extends GrowthTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        EntitlementService::flushSchemaCache();
        Http::preventStrayRequests();
        $this->seed(SubscriptionPlanSeeder::class);
        config(['services.razorpay.webhook_secret' => 'whsec_test', 'services.razorpay.key_id' => 'rzp_test_key', 'services.razorpay.key_secret' => 'rzp_secret']);
    }

    public function test_plans_are_public_after_seeding(): void
    {
        $res = $this->getJson('/api/v1/subscriptions/plans')->assertOk()->assertJsonPath('success', true);
        $this->assertCount(2, $res->json('data'));
        $this->assertSame(['monthly', 'annual'], array_column($res->json('data'), 'billing_cycle'));
        $this->assertSame(100000, $res->json('data.0.amount'));
        $this->assertTrue($res->json('data.0.entitlements.features.scheduled_reports'));

        // Idempotent re-seed.
        $this->seed(SubscriptionPlanSeeder::class);
        $this->assertCount(2, $this->getJson('/api/v1/subscriptions/plans')->json('data'));
    }

    public function test_trial_business_gets_access_entitlements_usage_and_current(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(10)]);
        $this->makeContact('919800000001');
        $this->makeContact('919800000002');

        $this->getJson('/api/v1/subscriptions/access', $this->authHeaders())->assertOk()
            ->assertJsonPath('data.has_access', true)
            ->assertJsonPath('data.status', 'trial')
            ->assertJsonPath('data.is_trial', true)
            ->assertJsonPath('data.trial_days_left', 10);

        $this->getJson('/api/v1/subscriptions/entitlements', $this->authHeaders())->assertOk()
            ->assertJsonPath('data.features.ai_agent', true)
            ->assertJsonPath('data.limits.automation_triggers_per_month', 5000);

        $this->getJson('/api/v1/subscriptions/usage', $this->authHeaders())->assertOk()
            ->assertJsonPath('data.contacts.used', 2)
            ->assertJsonPath('data.contacts.limit', null)
            ->assertJsonPath('data.team_members.used', 1);

        $this->getJson('/api/v1/subscriptions/current', $this->authHeaders())->assertOk()->assertJsonPath('data', null);
    }

    public function test_expired_trial_is_denied_and_role_gates_apply(): void
    {
        $this->createTenant(['operator'], ['trial_ends_at' => now()->subDay()]);
        $this->getJson('/api/v1/subscriptions/access', $this->authHeaders())->assertOk()
            ->assertJsonPath('data.has_access', false)->assertJsonPath('data.status', 'expired');
        $this->getJson('/api/v1/subscriptions/entitlements', $this->authHeaders())->assertOk()
            ->assertJsonPath('data.features.chatbot_builder', false)->assertJsonPath('data.limits.contacts_max', 0);
        $this->getJson('/api/v1/subscriptions/current', $this->authHeaders())->assertStatus(403);
    }

    public function test_ensure_entitlement_blocks_over_limit_and_expired(): void
    {
        Route::middleware(['api', 'auth:sanctum', 'business', 'business.required', EnsureEntitlement::class.':contacts_max'])
            ->post('/api/v1/__e1_test/contacts', fn () => response()->json(['success' => true]));
        Route::middleware(['api', 'auth:sanctum', 'business', 'business.required', EnsureEntitlement::class.':scheduled_reports'])
            ->get('/api/v1/__e1_test/reports', fn () => response()->json(['success' => true]));

        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(5)]);
        $this->makeContact('919800000001');
        $this->makeContact('919800000002');

        // Unlimited on the trial → allowed.
        $this->postJson('/api/v1/__e1_test/contacts', [], $this->authHeaders())->assertOk();

        // Subscribed to a plan whose contact cap is already used up → 403 PLAN_LIMIT_REACHED.
        $plan = \App\Models\SubscriptionPlan::findFor('pro', 'monthly');
        $ent = $plan->entitlements;
        $ent['limits']['contacts_max'] = 2;
        $ent['features']['scheduled_reports'] = false;
        $plan->update(['entitlements' => $ent]);
        $this->inTenant(fn () => Subscription::create(['plan_name' => 'pro', 'billing_cycle' => 'monthly', 'status' => 'active', 'provider' => 'razorpay']));

        $this->postJson('/api/v1/__e1_test/contacts', [], $this->authHeaders())->assertStatus(403)
            ->assertJsonPath('success', false)->assertJsonPath('data.code', 'PLAN_LIMIT_REACHED')
            ->assertJsonPath('data.limit', 2)->assertJsonPath('data.used', 2);
        $this->getJson('/api/v1/__e1_test/reports', $this->authHeaders())->assertStatus(403)
            ->assertJsonPath('data.code', 'PLAN_UPGRADE_REQUIRED');

        $svc = app(EntitlementService::class);
        $this->assertSame(2, $svc->limitFor($this->business->id, 'contacts_max'));
        $this->assertNull($svc->limitFor($this->business->id, 'segments_max'));
        $this->assertSame(['allowed' => false, 'reason' => 'plan_limit_reached'], array_intersect_key($svc->check($this->business->id, 'contacts_max'), ['allowed' => 1, 'reason' => 1]));

        // No subscription + expired trial → 402.
        Subscription::withoutGlobalScopes()->delete();
        $this->business->update(['trial_ends_at' => now()->subDay()]);
        $this->getJson('/api/v1/__e1_test/reports', $this->authHeaders())->assertStatus(402)
            ->assertJsonPath('data.code', 'SUBSCRIPTION_REQUIRED');
    }

    private function postWebhook(array $body, ?string $signature = null, ?string $eventId = null)
    {
        $raw = json_encode($body);
        $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json',
            'X-Razorpay-Signature' => $signature ?? hash_hmac('sha256', $raw, 'whsec_test')];
        if ($eventId) {
            $headers['X-Razorpay-Event-Id'] = $eventId;
        }

        return $this->call('POST', '/api/v1/subscriptions/webhook', [], [], [], $this->transformHeadersToServerVars($headers), $raw);
    }

    public function test_razorpay_webhook_activates_subscription_and_is_idempotent(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->subDay()]);
        $sub = $this->inTenant(fn () => Subscription::create([
            'plan_name' => 'pro', 'billing_cycle' => 'monthly', 'status' => 'created', 'provider' => 'razorpay',
            'razorpay_subscription_id' => 'sub_TEST123', 'total_count' => 12,
        ]));

        $start = now()->timestamp;
        $body = [
            'event' => 'subscription.charged',
            'payload' => [
                'subscription' => ['entity' => ['id' => 'sub_TEST123', 'current_start' => $start, 'current_end' => $start + 30 * 86400, 'paid_count' => 1, 'remaining_count' => 11]],
                'payment' => ['entity' => ['id' => 'pay_ABC', 'amount' => 118000, 'currency' => 'INR', 'order_id' => 'order_1', 'invoice_id' => 'inv_1', 'created_at' => $start]],
            ],
        ];

        $this->postWebhook($body, null, 'evt_1')->assertOk()->assertJsonPath('data.duplicate', false);
        $sub->refresh();
        $this->assertSame('active', $sub->status);
        $this->assertSame(1, $sub->paid_count);
        $this->assertNotNull($sub->current_end);
        $this->assertSame(1, SubscriptionPayment::withoutGlobalScopes()->count());

        // Same event id again → ignored; same payment under a new event id → still one payment.
        $this->postWebhook($body, null, 'evt_1')->assertOk()->assertJsonPath('data.duplicate', true);
        $this->postWebhook($body, null, 'evt_2')->assertOk();
        $this->assertSame(1, SubscriptionPayment::withoutGlobalScopes()->count());

        // Access now comes from the subscription.
        $this->getJson('/api/v1/subscriptions/access', $this->authHeaders())->assertOk()
            ->assertJsonPath('data.status', 'subscribed')->assertJsonPath('data.plan_display_name', 'Monthly');

        // Invoice data with inclusive GST split (India / same state → CGST+SGST).
        $this->inTenant(fn () => \App\Models\BillingDetail::create([
            'company_name' => 'Acme', 'address_line1' => '1 Road', 'city' => 'Surat', 'zip' => '395001', 'state' => '', 'country' => 'India', 'tax_id' => '24ABCDE1234F1Z5',
        ]));
        $paymentId = SubscriptionPayment::withoutGlobalScopes()->value('id');
        $this->getJson("/api/v1/subscriptions/payments/{$paymentId}/invoice", $this->authHeaders())->assertOk()
            ->assertJsonPath('data.totals.total', 1180)
            ->assertJsonPath('data.totals.sub_total', 1000)
            ->assertJsonPath('data.totals.gst_total', 180);
        $html = $this->get("/api/v1/subscriptions/payments/{$paymentId}/invoice?format=html", $this->authHeaders());
        $html->assertOk();
        $this->assertStringContainsString('Tax Invoice', $html->getContent());
        $this->getJson('/api/v1/subscriptions/payments', $this->authHeaders())->assertOk()->assertJsonPath('pagination.total', 1);

        // Cancellation event.
        $this->postWebhook(['event' => 'subscription.cancelled', 'payload' => ['subscription' => ['entity' => ['id' => 'sub_TEST123']]]], null, 'evt_3')->assertOk();
        $this->assertSame('cancelled', $sub->refresh()->status);
    }

    public function test_razorpay_webhook_rejects_bad_signature(): void
    {
        $this->createTenant();
        $sub = $this->inTenant(fn () => Subscription::create([
            'plan_name' => 'pro', 'billing_cycle' => 'monthly', 'status' => 'created', 'razorpay_subscription_id' => 'sub_X',
        ]));
        $body = ['event' => 'subscription.activated', 'payload' => ['subscription' => ['entity' => ['id' => 'sub_X']]]];

        $this->postWebhook($body, 'deadbeef')->assertStatus(401)->assertJsonPath('success', false);
        $this->call('POST', '/api/v1/subscriptions/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode($body))
            ->assertStatus(401);
        $this->assertSame('created', $sub->refresh()->status);
    }

    public function test_verify_payment_checks_signature_and_create_requires_billing_details(): void
    {
        $this->createTenant();
        $this->inTenant(fn () => Subscription::create([
            'plan_name' => 'pro', 'billing_cycle' => 'monthly', 'status' => 'created', 'razorpay_subscription_id' => 'sub_V',
        ]));
        Http::fake(['api.razorpay.com/*' => Http::response(['amount' => 118000, 'currency' => 'INR'])]);

        $this->postJson('/api/v1/subscriptions/verify-payment', [
            'razorpay_payment_id' => 'pay_V', 'razorpay_subscription_id' => 'sub_V', 'razorpay_signature' => 'bad',
        ], $this->authHeaders())->assertStatus(401);

        $sig = hash_hmac('sha256', 'pay_V|sub_V', 'rzp_secret');
        $this->postJson('/api/v1/subscriptions/verify-payment', [
            'razorpay_payment_id' => 'pay_V', 'razorpay_subscription_id' => 'sub_V', 'razorpay_signature' => $sig,
        ], $this->authHeaders())->assertOk()->assertJsonPath('data.verified', true);
        $this->assertSame('active', Subscription::withoutGlobalScopes()->where('razorpay_subscription_id', 'sub_V')->value('status'));
        $this->assertSame(118000, (int) SubscriptionPayment::withoutGlobalScopes()->where('razorpay_payment_id', 'pay_V')->value('amount'));

        // New subscription while one is live → 400; another business without billing details → 400.
        $this->postJson('/api/v1/subscriptions', ['plan_name' => 'pro', 'billing_cycle' => 'annual'], $this->authHeaders())
            ->assertStatus(400)->assertJsonPath('message', 'Billing details required. Please add your billing information before subscribing.');
    }

    public function test_create_subscription_calls_razorpay(): void
    {
        config(['services.razorpay.plan_monthly' => 'plan_M']);
        $this->seed(SubscriptionPlanSeeder::class);
        $this->createTenant();
        $this->putJson('/api/v1/billing/details', [
            'company_name' => 'Acme', 'address_line1' => '1 Road', 'city' => 'Surat', 'zip' => '395001', 'state' => 'Gujarat', 'country' => 'India',
        ], $this->authHeaders())->assertStatus(422); // GSTIN required in India

        $this->putJson('/api/v1/billing/details', [
            'company_name' => 'Acme', 'address_line1' => '1 Road', 'city' => 'Surat', 'zip' => '395001', 'state' => 'Gujarat', 'country' => 'India', 'tax_id' => '24ABCDE1234F1Z5',
        ], $this->authHeaders())->assertOk()->assertJsonPath('data.company_name', 'Acme');
        $this->getJson('/api/v1/billing/details', $this->authHeaders())->assertOk()
            ->assertJsonPath('data.billing_info.city', 'Surat')->assertJsonPath('data.checkout_provider', 'razorpay');

        Http::fake(['api.razorpay.com/v1/subscriptions' => Http::response([
            'id' => 'sub_NEW', 'short_url' => 'https://rzp.io/i/x', 'total_count' => 12, 'paid_count' => 0, 'remaining_count' => 12,
        ])]);
        $this->postJson('/api/v1/subscriptions', ['plan_name' => 'pro', 'billing_cycle' => 'monthly'], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.short_url', 'https://rzp.io/i/x')->assertJsonPath('data.razorpay_key_id', 'rzp_test_key')
            ->assertJsonPath('data.subscription.status', 'created');
        Http::assertSent(fn ($r) => $r->url() === 'https://api.razorpay.com/v1/subscriptions' && $r['plan_id'] === 'plan_M');

        // Not configured → 501.
        config(['services.razorpay.key_id' => null]);
        $this->postJson('/api/v1/subscriptions', ['plan_name' => 'pro', 'billing_cycle' => 'monthly'], $this->authHeaders())->assertStatus(501);
        $this->assertSame('created', Subscription::withoutGlobalScopes()->where('razorpay_subscription_id', 'sub_NEW')->value('status'));
        $this->postJson('/api/v1/subscriptions/change/cancel', [], $this->authHeaders())->assertOk();
        $this->assertSame('cancelled', Subscription::withoutGlobalScopes()->where('razorpay_subscription_id', 'sub_NEW')->value('status'));
    }

    public function test_billing_charges_local_estimate(): void
    {
        $this->createTenant(['owner'], ['waba_id' => null]);
        $contact = $this->makeContact();
        $tpl = $this->makeTemplate('promo');
        $this->inTenant(function () use ($contact, $tpl) {
            $conv = app(\App\Services\Inbox\ConversationService::class)->findOrCreateForContact($contact);
            app(\App\Services\Inbox\OutboundMessageService::class)->sendTemplate($conv, $tpl, [], null);
            app(\App\Services\Inbox\OutboundMessageService::class)->sendText($conv, 'hi', null);
        });

        $today = now()->setTimezone('Asia/Kolkata')->toDateString();
        $this->getJson("/api/v1/billing/charges?from_date={$today}&to_date={$today}", $this->authHeaders())->assertOk()
            ->assertJsonPath('data.source', 'estimate')
            ->assertJsonPath('data.totals.volume', 2)
            ->assertJsonPath('data.totals.paid_volume', 1)
            ->assertJsonPath('data.cost_available', false);
        $this->getJson('/api/v1/billing/charges?from_date=2020-01-01&to_date=2020-01-02', $this->authHeaders())->assertStatus(400);
    }
}
