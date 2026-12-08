<?php

namespace Tests\Feature\Growth\Connectors;

use App\Models\ConnectorApiBusinessLimit;
use App\Models\ConnectorApiLog;
use App\Models\ConnectorApiUsage;
use App\Models\Contact;
use App\Models\Conversation;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Growth\GrowthTestCase;

class PublicApiTest extends GrowthTestCase
{
    private function tenantWithToken(array $scopes, ?int $rateLimit = 1000): string
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(7)]);
        if ($rateLimit !== null) {
            $this->limits($rateLimit, 100000);
        }

        return $this->postJson('/api/v1/connectors/api/tokens', ['name' => 'Integration '.uniqid(), 'scopes' => $scopes], $this->authHeaders())
            ->assertCreated()->json('data.token');
    }

    private function limits(int $rate, int $monthly): void
    {
        $this->inTenant(fn () => ConnectorApiBusinessLimit::create([
            'limit_tier' => 'custom', 'monthly_api_call_limit' => $monthly, 'rate_limit_window_seconds' => 10,
            'general_rate_limit' => $rate, 'contacts_rate_limit' => $rate, 'messages_read_rate_limit' => $rate, 'messages_send_rate_limit' => $rate,
            'conversations_rate_limit' => $rate, 'templates_rate_limit' => $rate, 'campaigns_rate_limit' => $rate, 'analytics_rate_limit' => $rate,
            'media_rate_limit' => $rate, 'operators_rate_limit' => $rate, 'is_custom_override' => true,
        ]));
    }

    private function bearer(string $raw): array
    {
        return ['Authorization' => 'Bearer '.$raw, 'Accept' => 'application/json'];
    }

    public function test_rejects_missing_and_invalid_tokens(): void
    {
        $this->getJson('/api/v1/public/contacts')->assertStatus(401)->assertJsonPath('code', 'TOKEN_MISSING');
        $this->getJson('/api/v1/public/contacts', $this->bearer('wa_live_not-a-real-token'))
            ->assertStatus(401)->assertJsonPath('code', 'TOKEN_INVALID')->assertJsonPath('success', false);
    }

    public function test_rejects_token_without_scope(): void
    {
        $raw = $this->tenantWithToken(['templates:read']);
        $this->getJson('/api/v1/public/contacts', $this->bearer($raw))
            ->assertStatus(403)->assertJsonPath('code', 'INSUFFICIENT_SCOPE');
        $this->postJson('/api/v1/public/contacts', ['phone' => '+919876543210'], $this->bearer($raw))->assertStatus(403);
    }

    public function test_contacts_list_and_create_with_scope(): void
    {
        $raw = $this->tenantWithToken(['contacts:read', 'contacts:write']);
        $this->makeContact('919800000001');
        Event::fake(['App\\Events\\Domain\\ContactCreated']);

        $this->getJson('/api/v1/public/contacts', $this->bearer($raw))->assertOk()
            ->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.phone', '919800000001');

        $created = $this->postJson('/api/v1/public/contacts', [
            'phone' => '9876543210', 'name' => 'Asha', 'attributes' => ['city' => 'Pune'],
        ], $this->bearer($raw))->assertCreated();
        $created->assertJsonPath('data.phone', '919876543210')->assertJsonPath('data.country_code', '91')
            ->assertJsonPath('data.contact_no', '9876543210')->assertJsonPath('data.attributes.city', 'Pune');
        $this->assertStringStartsWith('API: Integration', $created->json('data.source'));
        Event::assertDispatched('App\\Events\\Domain\\ContactCreated');

        $contact = Contact::withoutGlobalScopes()->where('wa_id', '919876543210')->firstOrFail();
        $this->assertSame($this->business->id, $contact->business_id);

        $this->postJson('/api/v1/public/contacts', ['phone' => '+91 98765 43210'], $this->bearer($raw))->assertStatus(409);
        $this->postJson('/api/v1/public/contacts', ['phone' => '12'], $this->bearer($raw))->assertStatus(400);

        $this->patchJson("/api/v1/public/contacts/{$contact->id}", ['name' => 'Asha K'], $this->bearer($raw))
            ->assertOk()->assertJsonPath('data.name', 'Asha K');
        $this->deleteJson("/api/v1/public/contacts/{$contact->id}", [], $this->bearer($raw))->assertOk();
        $this->getJson("/api/v1/public/contacts/{$contact->id}", $this->bearer($raw))->assertNotFound();

        // every call was audit-logged and counted
        $this->assertGreaterThanOrEqual(6, ConnectorApiLog::withoutGlobalScopes()->count());
        $usage = ConnectorApiUsage::withoutGlobalScopes()->firstOrFail();
        $this->assertSame(ConnectorApiLog::withoutGlobalScopes()->count(), $usage->total_calls);
    }

    public function test_tenant_isolation(): void
    {
        $raw = $this->tenantWithToken(['contacts:read']);
        $this->createTenant(); // another business
        $other = $this->makeContact('919811111111');
        $this->getJson('/api/v1/public/contacts', $this->bearer($raw))->assertOk()->assertJsonPath('pagination.total', 0);
        $this->getJson("/api/v1/public/contacts/{$other->id}", $this->bearer($raw))->assertNotFound();
    }

    public function test_rate_limit_returns_429_after_the_limit(): void
    {
        $raw = $this->tenantWithToken(['contacts:read'], null);
        $this->inTenant(fn () => ConnectorApiBusinessLimit::create([
            'limit_tier' => 'custom', 'monthly_api_call_limit' => 1000, 'rate_limit_window_seconds' => 60,
            'general_rate_limit' => 2, 'contacts_rate_limit' => 2, 'messages_read_rate_limit' => 2, 'messages_send_rate_limit' => 2,
            'conversations_rate_limit' => 2, 'templates_rate_limit' => 2, 'campaigns_rate_limit' => 2, 'analytics_rate_limit' => 2,
            'media_rate_limit' => 2, 'operators_rate_limit' => 2, 'is_custom_override' => true,
        ]));

        $this->getJson('/api/v1/public/contacts', $this->bearer($raw))->assertOk()->assertHeader('X-RateLimit-Limit', '2');
        $this->getJson('/api/v1/public/contacts', $this->bearer($raw))->assertOk()->assertHeader('X-RateLimit-Remaining', '0');
        $this->getJson('/api/v1/public/contacts', $this->bearer($raw))
            ->assertStatus(429)->assertJsonPath('code', 'API_RATE_LIMIT_EXCEEDED')->assertJsonPath('success', false);

        $this->assertSame(1, ConnectorApiUsage::withoutGlobalScopes()->value('rate_limited_calls'));
    }

    public function test_monthly_quota_returns_429(): void
    {
        $raw = $this->tenantWithToken(['contacts:read'], null);
        $this->inTenant(fn () => ConnectorApiUsage::create(['month_key' => now('UTC')->format('Y-m'), 'total_calls' => 1000]));
        $this->getJson('/api/v1/public/contacts', $this->bearer($raw))->assertStatus(429)->assertJsonPath('code', 'MONTHLY_API_LIMIT_EXCEEDED');
    }

    public function test_revoked_and_expired_tokens_are_rejected(): void
    {
        $raw = $this->tenantWithToken(['contacts:read'], null);
        $this->getJson('/api/v1/public/connector-test', $this->bearer($raw))->assertOk()
            ->assertJsonPath('data.business_id', $this->business->id);

        $id = $this->getJson('/api/v1/connectors/api/tokens', $this->authHeaders())->json('data.0.id');
        $this->deleteJson("/api/v1/connectors/api/tokens/{$id}", [], $this->authHeaders())->assertOk();
        $this->getJson('/api/v1/public/contacts', $this->bearer($raw))->assertStatus(401)->assertJsonPath('code', 'TOKEN_REVOKED');

        $expired = $this->postJson('/api/v1/connectors/api/tokens', ['name' => 'Exp', 'scopes' => ['contacts:read'],
            'expires_at' => now()->addMinute()->toIso8601String()], $this->authHeaders())->json('data.token');
        $this->travel(2)->minutes();
        $this->getJson('/api/v1/public/contacts', $this->bearer($expired))->assertStatus(401)->assertJsonPath('code', 'TOKEN_EXPIRED');
    }

    public function test_inactive_subscription_is_refused(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->subDay()]);
        $raw = $this->postJson('/api/v1/connectors/api/tokens', ['name' => 'x', 'scopes' => ['contacts:read']], $this->authHeaders())->json('data.token');
        if (! \Illuminate\Support\Facades\Schema::hasTable('subscriptions')) {
            $this->markTestSkipped('Subscription tables not installed.');
        }
        $this->getJson('/api/v1/public/contacts', $this->bearer($raw))->assertStatus(403)->assertJsonPath('code', 'SUBSCRIPTION_INACTIVE');
    }

    public function test_send_messages_and_conversation_actions(): void
    {
        $raw = $this->tenantWithToken(['messages:send', 'messages:read', 'conversations:read', 'conversations:write', 'conversations:assign', 'templates:read']);
        $this->makeTemplate('promo');
        $this->makeTemplate('draft_one', ['status' => 'DRAFT']);

        $sent = $this->postJson('/api/v1/public/messages/send', [
            'phone' => '+919822222222', 'type' => 'template', 'template_name' => 'promo', 'parameters' => ['body' => ['Asha']],
        ], $this->bearer($raw))->assertOk();
        $this->assertSame('api', $sent->json('data.sender_type'));
        $this->assertSame('out.sendTemplate', self::$sent[0][0]);
        $this->assertSame([['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Asha']]]], self::$sent[0][3]);

        $this->postJson('/api/v1/public/messages/send', ['phone' => '+919822222222', 'type' => 'template', 'template_name' => 'draft_one'], $this->bearer($raw))
            ->assertStatus(400);
        $this->postJson('/api/v1/public/messages/send', ['type' => 'text', 'text' => 'hi'], $this->bearer($raw))->assertStatus(400);

        $conversationId = $sent->json('data.conversation_id');
        $this->postJson('/api/v1/public/messages/send', ['conversation_id' => $conversationId, 'type' => 'text', 'text' => 'Hello'], $this->bearer($raw))
            ->assertOk()->assertJsonPath('data.text', 'Hello');

        $this->getJson("/api/v1/public/messages?conversation_id={$conversationId}", $this->bearer($raw))->assertOk()->assertJsonPath('pagination.total', 2);
        $this->getJson('/api/v1/public/conversations', $this->bearer($raw))->assertOk()->assertJsonPath('data.0.id', $conversationId);
        $this->getJson("/api/v1/public/conversations/{$conversationId}", $this->bearer($raw))->assertOk()
            ->assertJsonPath('data.conversation.contact.phone', '919822222222');
        $this->getJson("/api/v1/public/conversations/{$conversationId}/transcript", $this->bearer($raw))->assertOk()
            ->assertJsonPath('data.content', fn ($c) => str_contains($c, 'API: Hello'));
        $this->patchJson("/api/v1/public/conversations/{$conversationId}", ['status' => 'solved', 'is_favorite' => true], $this->bearer($raw))
            ->assertOk()->assertJsonPath('data.status', 'solved')->assertJsonPath('data.is_favorite', true);
        $this->postJson("/api/v1/public/conversations/{$conversationId}/read", [], $this->bearer($raw))->assertOk();

        Event::fake(['App\\Events\\Domain\\ConversationAssigned']);
        $this->postJson("/api/v1/public/conversations/{$conversationId}/assign", ['assignee_id' => $this->user->id], $this->bearer($raw))
            ->assertOk()->assertJsonPath('data.assignee_id', $this->user->id)->assertJsonPath('data.is_bot_active', false);
        Event::assertDispatched('App\\Events\\Domain\\ConversationAssigned');
        $this->postJson("/api/v1/public/conversations/{$conversationId}/assign", ['assignee_id' => (string) \Illuminate\Support\Str::uuid()], $this->bearer($raw))
            ->assertStatus(400);

        $this->postJson("/api/v1/public/conversations/{$conversationId}/pin", ['user_id' => $this->user->id], $this->bearer($raw))
            ->assertOk()->assertJsonPath('data.is_pinned', true);
        $this->getJson("/api/v1/public/conversations?user_id={$this->user->id}", $this->bearer($raw))->assertJsonPath('data.0.is_pinned', true);
        $this->postJson("/api/v1/public/conversations/{$conversationId}/unpin", ['user_id' => $this->user->id], $this->bearer($raw))
            ->assertOk()->assertJsonPath('data.is_pinned', false);

        $this->assertSame(1, Conversation::withoutGlobalScopes()->count());
    }

    public function test_operators_teams_templates_media_and_openapi(): void
    {
        $raw = $this->tenantWithToken(['operators:read', 'templates:read', 'media:write']);
        $this->makeTemplate('welcome');
        $this->getJson('/api/v1/public/operators', $this->bearer($raw))->assertOk()->assertJsonPath('data.0.id', $this->user->id);
        $this->getJson('/api/v1/public/teams', $this->bearer($raw))->assertOk();
        $this->getJson('/api/v1/public/message-templates?status=approved', $this->bearer($raw))->assertOk()->assertJsonPath('data.0.name', 'welcome');

        \Illuminate\Support\Facades\Storage::fake('public');
        $file = \Illuminate\Http\UploadedFile::fake()->image('photo.jpg');
        $this->post('/api/v1/public/media', ['file' => $file], $this->bearer($raw))->assertCreated()->assertJsonPath('data.media_type', 'image');

        $spec = $this->getJson('/api/v1/public/openapi.json')->assertOk();
        $this->assertSame('3.0.3', $spec->json('openapi'));
        $this->assertStringEndsWith('/api/v1/public', $spec->json('servers.0.url'));
        $this->assertArrayHasKey('/contacts', $spec->json('paths'));
    }

    public function test_campaign_and_analytics_delegation(): void
    {
        $raw = $this->tenantWithToken(['campaigns:read', 'analytics:read']);
        if (! class_exists('App\\Services\\Campaigns\\CampaignService')) {
            $this->getJson('/api/v1/public/campaigns', $this->bearer($raw))->assertStatus(501);
        } else {
            $this->getJson('/api/v1/public/campaigns', $this->bearer($raw))->assertOk();
        }
        if (! class_exists('App\\Services\\Analytics\\InboxAnalyticsService')) {
            $this->markTestSkipped('InboxAnalyticsService not available yet.');
        }
        $this->getJson('/api/v1/public/analytics/inbox/overview', $this->bearer($raw))->assertOk();
    }
}
