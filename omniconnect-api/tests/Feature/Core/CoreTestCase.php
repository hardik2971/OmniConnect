<?php

namespace Tests\Feature\Core;

use App\Models\Business;
use App\Models\BusinessUser;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Base for messaging-core feature tests: tenant/token helpers and a faked Meta Graph API. */
abstract class CoreTestCase extends TestCase
{
    use RefreshDatabase;

    protected Business $business;

    protected User $owner;

    protected string $token;

    /** Requests sent to graph.facebook.com (decoded JSON bodies). */
    protected array $graphCalls = [];

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::set(null);
        config([
            'services.meta.app_secret' => 'test-app-secret',
            'services.meta.webhook_verify_token' => 'verify-me',
            'services.meta.graph_url' => 'https://graph.facebook.com',
            'services.meta.graph_version' => 'v23.0',
        ]);
        $this->graphCalls = [];
        $counter = 0;
        Http::fake([
            'graph.facebook.com/*' => function ($request) use (&$counter) {
                $this->graphCalls[] = ['method' => $request->method(), 'url' => $request->url(), 'body' => json_decode($request->body(), true)];

                return Http::response(str_contains($request->url(), '/messages')
                    ? ['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.OUT'.(++$counter)]]]
                    : ['success' => true]);
            },
        ]);
    }

    protected function tearDown(): void
    {
        Tenant::set(null);
        parent::tearDown();
    }

    protected function createTenant(array $roles = ['owner'], bool $connected = true): void
    {
        $user = User::create(['name' => 'Owner', 'email' => uniqid('owner').'@example.com', 'password' => 'Password123', 'is_email_verified' => true]);
        $business = Business::create(array_merge([
            'name' => 'Core Biz', 'owner_user_id' => $user->id, 'timezone' => 'Asia/Kolkata',
        ], $connected ? [
            'channel_status' => 'connected', 'phone_number_id' => '111222333', 'waba_id' => '444555666',
            'access_token' => 'test-token', 'phone_number' => '919000000000',
        ] : []));
        BusinessUser::create(['business_id' => $business->id, 'user_id' => $user->id, 'roles' => $roles, 'accepted_at' => now()]);
        $user->update(['current_business_id' => $business->id]);
        $t = $user->createToken('test');
        $t->accessToken->forceFill(['business_id' => $business->id])->save();

        $this->owner = $user;
        $this->business = $business;
        $this->token = $t->plainTextToken;
    }

    protected function api(): static
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$this->token, 'Accept' => 'application/json']);
    }

    /** Posts a signed WhatsApp webhook payload. */
    protected function webhook(array $payload)
    {
        $raw = json_encode($payload);
        Tenant::set(null);

        return $this->call('POST', '/api/v1/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $raw, 'test-app-secret'),
        ], $raw);
    }

    protected function inboundPayload(string $from, string $wamid, array $message, string $name = 'Asha'): array
    {
        return ['object' => 'whatsapp_business_account', 'entry' => [['id' => '444555666', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp',
            'metadata' => ['display_phone_number' => '919000000000', 'phone_number_id' => '111222333'],
            'contacts' => [['profile' => ['name' => $name], 'wa_id' => $from]],
            'messages' => [array_merge(['from' => $from, 'id' => $wamid, 'timestamp' => (string) now()->timestamp], $message)],
        ]]]]]];
    }

    protected function statusPayload(string $wamid, string $status, string $to = '919876543210'): array
    {
        return ['object' => 'whatsapp_business_account', 'entry' => [['id' => '444555666', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp',
            'metadata' => ['display_phone_number' => '919000000000', 'phone_number_id' => '111222333'],
            'statuses' => [['id' => $wamid, 'status' => $status, 'timestamp' => (string) now()->timestamp, 'recipient_id' => $to]],
        ]]]]]];
    }
}
