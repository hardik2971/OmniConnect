<?php

namespace Tests\Feature\Growth\Billing;

use App\Models\FeatureFlag;
use App\Models\LandingPageNotification;
use App\Services\Landing\LandingNotificationService;
use App\Services\Landing\WebPushSender;
use Database\Seeders\Growth\FeatureFlagSeeder;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Growth\GrowthTestCase;

class FeatureFlagsAndLandingTest extends GrowthTestCase
{
    public function test_feature_flag_crud_toggle_and_evaluate(): void
    {
        $this->seed(FeatureFlagSeeder::class);
        $this->seed(FeatureFlagSeeder::class); // idempotent
        $this->assertSame(14, FeatureFlag::count());

        $this->createTenant(['owner']);
        $list = $this->getJson('/api/v1/feature-flags?per_page=5', $this->authHeaders())->assertOk();
        $this->assertSame(14, $list->json('pagination.total'));
        $this->assertSame('Analytics', $list->json('data.0.name'));

        $id = $this->postJson('/api/v1/feature-flags', ['key' => 'beta_inbox', 'name' => 'Beta inbox'], $this->authHeaders())
            ->assertCreated()->assertJsonPath('data.enabled', false)->json('data.id');
        $this->postJson('/api/v1/feature-flags', ['key' => 'beta_inbox', 'name' => 'Dup'], $this->authHeaders())->assertStatus(422);

        $this->postJson('/api/v1/feature-flags/evaluate', ['key' => 'beta_inbox'], $this->authHeaders())->assertOk()
            ->assertJsonPath('data.enabled', false)->assertJsonPath('data.reason', 'disabled');
        $this->patchJson("/api/v1/feature-flags/{$id}/toggle", [], $this->authHeaders())->assertOk()->assertJsonPath('data.enabled', true);
        $this->postJson('/api/v1/feature-flags/evaluate', ['key' => 'beta_inbox'], $this->authHeaders())->assertOk()
            ->assertJsonPath('data.enabled', true)->assertJsonPath('data.reason', 'enabled');
        $this->postJson('/api/v1/feature-flags/evaluate', ['key' => 'nope'], $this->authHeaders())->assertOk()
            ->assertJsonPath('data.enabled', true)->assertJsonPath('data.reason', 'not_found');

        $this->patchJson("/api/v1/feature-flags/{$id}", ['name' => 'Beta Inbox 2'], $this->authHeaders())->assertOk()->assertJsonPath('data.name', 'Beta Inbox 2');
        $this->getJson("/api/v1/feature-flags/{$id}", $this->authHeaders())->assertOk()->assertJsonPath('data.key', 'beta_inbox');
        $this->deleteJson("/api/v1/feature-flags/{$id}", [], $this->authHeaders())->assertOk();
        $this->getJson("/api/v1/feature-flags/{$id}", $this->authHeaders())->assertNotFound();

        // Non-admins may read/evaluate but not write.
        $this->createTenant(['operator']);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/feature-flags', $this->authHeaders())->assertOk();
        $this->postJson('/api/v1/feature-flags', ['key' => 'x', 'name' => 'X'], $this->authHeaders())->assertForbidden();
    }

    public function test_landing_subscribe_unsubscribe_forget(): void
    {
        $endpoint = 'https://fcm.googleapis.com/fcm/send/abc123';
        $sub = ['endpoint' => $endpoint, 'keys' => ['p256dh' => 'BPk', 'auth' => 'auth1']];

        // Visitor accepts cookies (no push yet), then allows notifications.
        $this->postJson('/api/v1/landing-notifications/subscribe', ['visitor_id' => 'abcdef123456', 'locale' => 'en', 'page' => '/pricing'])
            ->assertOk()->assertJsonPath('success', true)->assertJsonPath('data', null);
        $this->postJson('/api/v1/landing-notifications/subscribe', ['visitor_id' => 'abcdef123456', 'subscription' => $sub])->assertOk();
        $this->assertSame(1, LandingPageNotification::count());
        $row = LandingPageNotification::first();
        $this->assertTrue($row->is_active);
        $this->assertSame('/pricing', $row->subscribed_page);
        $this->assertSame(hash('sha256', $endpoint), $row->endpoint_hash);

        // Unknown push host and bad visitor id are refused.
        $this->postJson('/api/v1/landing-notifications/subscribe', ['subscription' => ['endpoint' => 'https://evil.example.com/x', 'keys' => ['p256dh' => 'a', 'auth' => 'b']]])->assertStatus(400);
        $this->postJson('/api/v1/landing-notifications/subscribe', ['visitor_id' => 'BAD'])->assertStatus(422);

        $this->postJson('/api/v1/landing-notifications/unsubscribe', ['endpoint' => $endpoint])->assertOk();
        $this->assertFalse($row->fresh()->is_active);

        // Forget keeps a row that holds a push subscription but drops the visitor id.
        $this->postJson('/api/v1/landing-notifications/forget', ['visitor_id' => 'abcdef123456'])->assertOk();
        $this->assertNull($row->fresh()->visitor_id);

        // A visitor-only row is deleted on forget.
        $this->postJson('/api/v1/landing-notifications/subscribe', ['visitor_id' => 'zzzzzz999999'])->assertOk();
        $this->postJson('/api/v1/landing-notifications/forget', ['visitor_id' => 'zzzzzz999999'])->assertOk();
        $this->assertSame(1, LandingPageNotification::count());

        // Retention: inactive + unseen for 13 months is pruned.
        $row->forceFill(['last_seen_at' => now()->subMonths(14)])->save();
        $this->artisan('landing:prune-devices')->assertSuccessful();
        $this->assertSame(0, LandingPageNotification::count());
    }

    public function test_landing_send_requires_secret_and_delivers(): void
    {
        $this->postJson('/api/v1/landing-notifications/send', ['title' => 'Hi', 'body' => 'There'])->assertNotFound();
        // Start unconfigured whatever the local .env holds: no VAPID keys means 501.
        config(['services.landing.push_admin_secret' => 's3cret', 'services.webpush.public_key' => null, 'services.webpush.private_key' => null]);
        $this->postJson('/api/v1/landing-notifications/send', ['title' => 'Hi', 'body' => 'There'], ['x-landing-push-secret' => 'nope'])->assertStatus(401);
        $this->postJson('/api/v1/landing-notifications/send', ['title' => 'Hi', 'body' => 'There'], ['x-landing-push-secret' => 's3cret'])->assertStatus(501);

        // Real VAPID + subscriber keys so encryption/signing runs end to end.
        $vapid = openssl_pkey_get_details(WebPushSender::newEcKey());
        $ua = openssl_pkey_get_details(WebPushSender::newEcKey());
        $pub = fn ($d) => WebPushSender::b64e("\x04".str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT).str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT));
        config(['services.webpush.public_key' => $pub($vapid), 'services.webpush.private_key' => WebPushSender::b64e(str_pad($vapid['ec']['d'], 32, "\0", STR_PAD_LEFT)), 'services.webpush.subject' => 'mailto:ops@example.com']);

        LandingPageNotification::create(['endpoint' => 'https://fcm.googleapis.com/fcm/send/ok', 'endpoint_hash' => LandingNotificationService::hashEndpoint('https://fcm.googleapis.com/fcm/send/ok'), 'p256dh' => $pub($ua), 'auth' => WebPushSender::b64e(random_bytes(16)), 'is_active' => true, 'locale' => 'en', 'last_seen_at' => now()]);
        LandingPageNotification::create(['endpoint' => 'https://fcm.googleapis.com/fcm/send/gone', 'endpoint_hash' => LandingNotificationService::hashEndpoint('https://fcm.googleapis.com/fcm/send/gone'), 'p256dh' => $pub($ua), 'auth' => WebPushSender::b64e(random_bytes(16)), 'is_active' => true, 'locale' => 'en', 'last_seen_at' => now()]);
        Http::fake([
            'fcm.googleapis.com/fcm/send/ok' => Http::response('', 201),
            'fcm.googleapis.com/fcm/send/gone' => Http::response('', 410),
        ]);

        $this->postJson('/api/v1/landing-notifications/send', ['title' => 'Launch', 'body' => 'New stuff', 'url' => '/new'], ['x-landing-push-secret' => 's3cret'])
            ->assertOk()->assertJsonPath('data.total', 2)->assertJsonPath('data.sent', 1)->assertJsonPath('data.deactivated', 1);
        Http::assertSent(fn ($r) => str_starts_with($r->header('Authorization')[0] ?? '', 'vapid t=') && $r->header('Content-Encoding')[0] === 'aes128gcm');
        $this->assertSame(1, LandingPageNotification::where('is_active', true)->count());
    }
}
