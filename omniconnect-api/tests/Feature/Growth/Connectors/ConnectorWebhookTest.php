<?php

namespace Tests\Feature\Growth\Connectors;

use App\Events\Domain\InboundMessageReceived;
use App\Events\Domain\MessageStatusUpdated;
use App\Jobs\Connectors\DeliverConnectorWebhook;
use App\Models\ConnectorWebhook;
use App\Models\ConnectorWebhookLog;
use App\Models\Message;
use App\Services\Connectors\ConnectorWebhookDispatcher;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Growth\GrowthTestCase;

class ConnectorWebhookTest extends GrowthTestCase
{
    public function test_crud_events_and_numbers(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(7)]);
        $this->getJson('/api/v1/connectors/webhooks/events', $this->authHeaders())->assertOk()->assertJsonPath('data.0.value', 'message_received');
        $this->getJson('/api/v1/connectors/webhooks/numbers', $this->authHeaders())->assertOk()->assertJsonPath('data.0.phone_number', '919999999999');

        $this->postJson('/api/v1/connectors/webhooks', ['url' => 'not-a-url', 'event_types' => ['message_received']], $this->authHeaders())->assertStatus(422);
        $this->postJson('/api/v1/connectors/webhooks', ['url' => 'https://example.com/h', 'event_types' => ['bogus']], $this->authHeaders())->assertStatus(422);

        $created = $this->postJson('/api/v1/connectors/webhooks', [
            'url' => 'https://example.com/hook', 'status' => 'enabled', 'events' => ['message_received', 'message_received', 'message_read'],
        ], $this->authHeaders())->assertCreated();
        $id = $created->json('data.id');
        $this->assertSame(['message_received', 'message_read'], $created->json('data.event_types'));
        $this->assertStringStartsWith('whsec_', $created->json('data.secret'));

        $this->getJson('/api/v1/connectors/webhooks', $this->authHeaders())->assertOk()->assertJsonPath('pagination.total', 1);
        $patched = $this->patchJson("/api/v1/connectors/webhooks/{$id}", ['status' => 'disabled', 'regenerate_secret' => true], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.status', 'disabled');
        $this->assertNotSame($created->json('data.secret'), $patched->json('data.secret'));
        $this->deleteJson("/api/v1/connectors/webhooks/{$id}", [], $this->authHeaders())->assertOk();
        $this->deleteJson("/api/v1/connectors/webhooks/{$id}", [], $this->authHeaders())->assertNotFound();
    }

    public function test_delivery_is_signed_and_logged(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(7)]);
        $hook = $this->inTenant(fn () => ConnectorWebhook::create([
            'url' => 'https://hooks.example.com/in', 'status' => 'enabled', 'event_types' => ['message_received'], 'secret' => 'whsec_test_secret_123456',
        ]));
        $this->inTenant(fn () => ConnectorWebhook::create([
            'url' => 'https://hooks.example.com/other', 'status' => 'enabled', 'event_types' => ['message_read'], 'secret' => 'whsec_other_secret_12345',
        ]));
        Http::fake(['hooks.example.com/*' => Http::response('ok', 200)]);

        app(ConnectorWebhookDispatcher::class)->dispatch($this->business->id, 'message_received', ['message_id' => 'm1']);

        Http::assertSentCount(1);
        Http::assertSent(function (HttpRequest $req) {
            $ts = $req->header('X-OmniConnect-Timestamp')[0];
            $expected = 'sha256='.hash_hmac('sha256', $ts.'.'.$req->body(), 'whsec_test_secret_123456');

            return $req->url() === 'https://hooks.example.com/in'
                && $req->header('X-OmniConnect-Signature')[0] === $expected
                && $req->header('X-OmniConnect-Event')[0] === 'message_received'
                && json_decode($req->body(), true)['data']['message_id'] === 'm1';
        });

        $log = ConnectorWebhookLog::withoutGlobalScopes()->firstOrFail();
        $this->assertSame($hook->id, $log->connector_webhook_id);
        $this->assertSame(200, $log->status_code);
        $this->assertSame('message_received', $log->event_type);

        $this->getJson('/api/v1/connectors/webhooks/logs?event_type=message_received', $this->authHeaders())
            ->assertOk()->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.status_code', 200);
    }

    public function test_failed_delivery_is_logged_with_status(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(7)]);
        $this->inTenant(fn () => ConnectorWebhook::create([
            'url' => 'https://down.example.com/x', 'status' => 'enabled', 'event_types' => ['message_read'], 'secret' => 'whsec_aaaaaaaaaaaaaaaaaaaa',
        ]));
        Http::fake(['down.example.com/*' => Http::response('boom', 500)]);
        app(ConnectorWebhookDispatcher::class)->dispatch($this->business->id, 'message_read', ['x' => 1]);

        $log = ConnectorWebhookLog::withoutGlobalScopes()->firstOrFail();
        $this->assertSame(500, $log->status_code);
        $this->assertSame('boom', $log->response_body);
        $this->assertSame(3, DeliverConnectorWebhook::MAX_ATTEMPTS);
    }

    public function test_domain_events_fan_out_to_subscribed_webhooks(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(7)]);
        $this->inTenant(fn () => ConnectorWebhook::create([
            'url' => 'https://hooks.example.com/all', 'status' => 'enabled', 'secret' => 'whsec_bbbbbbbbbbbbbbbbbbbb',
            'event_types' => ['message_received', 'new_contact_message', 'message_delivered', 'template_message_sent'],
        ]));
        Http::fake(['hooks.example.com/*' => Http::response('ok', 200)]);

        $inbound = $this->makeInbound($this->makeContact(), 'hello');
        event(new InboundMessageReceived($inbound));
        $events = ConnectorWebhookLog::withoutGlobalScopes()->pluck('event_type')->all();
        $this->assertEqualsCanonicalizing(['message_received', 'new_contact_message'], $events);

        $out = $this->inTenant(fn () => Message::create([
            'conversation_id' => $inbound->conversation_id, 'direction' => 'outbound', 'type' => 'text', 'text' => 'yo',
            'sender_type' => 'user', 'status' => 'delivered',
        ]));
        event(new MessageStatusUpdated($out, 'delivered'));
        $this->assertSame(1, ConnectorWebhookLog::withoutGlobalScopes()->where('event_type', 'message_delivered')->count());
    }
}
