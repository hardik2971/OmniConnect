<?php

namespace Tests\Feature\Growth\Crm;

use App\Jobs\Connectors\DeliverConnectorWebhook;
use App\Mail\InvitationMail;
use App\Models\Business;
use App\Models\BusinessUser;
use App\Models\CannedResponse;
use App\Models\ConnectorApiLog;
use App\Models\ConnectorWebhook;
use App\Models\ConnectorWebhookLog;
use App\Models\Conversation;
use App\Models\KnowledgeBase;
use App\Models\KnowledgeBaseEntry;
use App\Models\User;
use App\Services\AI\AiAgentService;
use App\Services\AI\ClaudeClient;
use App\Services\Inbox\ConversationService;
use App\Services\Inbox\MessageFormatter;
use App\Services\Notifications\NotificationService;
use App\Services\WhatsApp\WhatsAppCloudService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Growth\GrowthTestCase;

/** Contact timeline, support tickets, sessions, workspace settings and the developer tools. */
class WorkspaceToolsTest extends GrowthTestCase
{
    private function member(array $roles): string
    {
        $user = User::create(['name' => 'Member', 'email' => uniqid('m').'@example.com', 'password' => 'Password123']);
        BusinessUser::create(['business_id' => $this->business->id, 'user_id' => $user->id, 'roles' => $roles, 'accepted_at' => now()]);
        $token = $user->createToken('test');
        $token->accessToken->forceFill(['business_id' => $this->business->id])->save();

        return $token->plainTextToken;
    }

    private function as(string $token): array
    {
        $this->app['auth']->forgetGuards();

        return $this->authHeaders($token);
    }

    public function test_contact_stage_company_and_mute(): void
    {
        $this->createTenant();
        $id = $this->postJson('/api/v1/contacts', ['name' => 'Asha', 'country_code' => '91', 'contact_no' => '9876543210', 'company' => 'Acme'], $this->authHeaders())
            ->assertCreated()->assertJsonPath('data.lifecycle_stage', 'lead')->assertJsonPath('data.company', 'Acme')->json('data.id');
        $this->patchJson("/api/v1/contacts/{$id}", ['lifecycle_stage' => 'boss'], $this->authHeaders())->assertStatus(422);
        $this->patchJson("/api/v1/contacts/{$id}", ['lifecycle_stage' => 'customer', 'is_muted' => true], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.lifecycle_stage', 'customer')->assertJsonPath('data.is_muted', true);
        $this->getJson('/api/v1/contacts?lifecycle_stage=customer&search=acme', $this->authHeaders())->assertJsonPath('pagination.total', 1);
        $this->getJson('/api/v1/contacts?lifecycle_stage=lead', $this->authHeaders())->assertJsonPath('pagination.total', 0);

        $this->postJson('/api/v1/contacts/import', ['rows' => [['name' => 'Ben', 'contact_no' => '+447700900123', 'Company' => 'Beta', 'Lifecycle Stage' => 'Opportunity']]], $this->authHeaders())->assertOk();
        $this->getJson('/api/v1/contacts?lifecycle_stage=opportunity', $this->authHeaders())->assertJsonPath('data.0.company', 'Beta')->assertJsonPath('data.0.attributes', []);
        // Updating without those columns keeps what was there.
        $this->postJson('/api/v1/contacts/import', ['rows' => [['name' => 'Ben B', 'contact_no' => '+447700900123']], 'update_existing' => true], $this->authHeaders())->assertOk();
        $this->getJson('/api/v1/contacts?lifecycle_stage=opportunity', $this->authHeaders())->assertJsonPath('data.0.name', 'Ben B')->assertJsonPath('data.0.company', 'Beta');
        $this->assertStringContainsString('Lifecycle Stage', $this->postJson('/api/v1/contacts/export', [], $this->authHeaders())->getContent());
    }

    public function test_contact_notes_and_activity(): void
    {
        $this->createTenant();
        $contact = $this->makeContact();
        $stage = $this->getJson('/api/v1/pipelines', $this->authHeaders())->json('data.0.stages.0.id');
        $this->postJson('/api/v1/deals', ['title' => 'Licence', 'stage_id' => $stage, 'contact_id' => $contact->id], $this->authHeaders())->assertCreated();
        $this->travel(1)->minutes();
        $note = $this->postJson("/api/v1/contacts/{$contact->id}/notes", ['body' => 'Prefers mornings'], $this->authHeaders())->assertCreated()->json('data.id');

        $this->getJson("/api/v1/contacts/{$contact->id}/activity", $this->authHeaders())->assertOk()
            ->assertJsonPath('data.items.0.type', 'note')->assertJsonPath('data.items.0.detail', 'Prefers mornings')
            ->assertJsonPath('data.items.1.type', 'deal')->assertJsonPath('data.next_before', null);

        $operator = $this->member(['operator']);
        $this->deleteJson("/api/v1/contacts/{$contact->id}/notes/{$note}", [], $this->as($operator))->assertForbidden();
        $this->deleteJson("/api/v1/contacts/{$contact->id}/notes/{$note}", [], $this->as($this->token))->assertOk();

        $this->createTenant();
        $this->getJson("/api/v1/contacts/{$contact->id}/activity", $this->as($this->token))->assertNotFound();
        $this->postJson("/api/v1/contacts/{$contact->id}/notes", ['body' => 'x'], $this->authHeaders())->assertNotFound();
    }

    public function test_activity_pages_without_losing_items(): void
    {
        $this->createTenant();
        $contact = $this->makeContact();
        for ($i = 1; $i <= 35; $i++) {
            $this->travel(1)->seconds();
            $this->postJson("/api/v1/contacts/{$contact->id}/notes", ['body' => "n{$i}"], $this->authHeaders())->assertCreated();
        }
        $first = $this->getJson("/api/v1/contacts/{$contact->id}/activity", $this->authHeaders())->assertJsonCount(30, 'data.items')->json('data');
        $this->getJson("/api/v1/contacts/{$contact->id}/activity?before={$first['next_before']}", $this->authHeaders())
            ->assertJsonCount(5, 'data.items')->assertJsonPath('data.items.0.detail', 'n5')->assertJsonPath('data.next_before', null);
    }

    public function test_support_ticket_conversation(): void
    {
        Mail::fake();
        Storage::fake('local');
        config(['services.support.email' => 'help@example.com', 'services.support.desk_secret' => 'desk-secret']);
        $this->createTenant();
        $operator = $this->member(['operator']);

        $ticket = $this->post('/api/v1/support-tickets', ['subject' => 'Sync failed', 'body' => 'It stops', 'category' => 'technical', 'priority' => 'high',
            'attachment' => UploadedFile::fake()->image('shot.png')], $this->as($operator))->assertCreated()->assertJsonPath('data.number', 1)->json('data');
        $this->post('/api/v1/support-tickets', ['subject' => 'x', 'body' => 'y', 'attachment' => UploadedFile::fake()->create('a.exe', 5)], $this->authHeaders($operator))->assertStatus(422);
        Mail::assertSent(InvitationMail::class, fn ($m) => $m->hasTo('help@example.com') && str_contains($m->bodyText, 'It stops'));
        $file = "/api/v1/support-tickets/{$ticket['id']}/messages/{$ticket['messages'][0]['id']}/attachment";
        $this->get($file, $this->authHeaders($operator))->assertOk()->assertDownload('shot.png');

        // Support answers with the shared secret only.
        $reply = "/api/v1/support-desk/tickets/{$ticket['id']}/reply";
        $this->postJson($reply, ['body' => 'Fixed'])->assertUnauthorized();
        $this->postJson($reply, ['body' => 'Fixed', 'resolve' => true], ['x-support-desk-secret' => 'desk-secret'])->assertOk();
        $this->getJson("/api/v1/support-tickets/{$ticket['id']}", $this->as($operator))->assertJsonPath('data.status', 'resolved')->assertJsonPath('data.messages.1.author_type', 'agent');

        $this->postJson("/api/v1/support-tickets/{$ticket['id']}/messages", ['body' => 'Still broken'], $this->authHeaders($operator))->assertCreated()->assertJsonPath('data.status', 'open');

        // The owner sees it; another member and another workspace don't.
        $this->getJson('/api/v1/support-tickets?search=%231', $this->as($this->token))->assertJsonPath('pagination.total', 1)->assertJsonPath('counts.open', 1);
        $this->getJson("/api/v1/support-tickets/{$ticket['id']}", $this->as($this->member(['operator'])))->assertNotFound();
        $this->postJson("/api/v1/support-tickets/{$ticket['id']}/close", [], $this->as($operator))->assertOk();
        $this->postJson("/api/v1/support-tickets/{$ticket['id']}/messages", ['body' => 'again'], $this->authHeaders($operator))->assertStatus(422);
        $this->createTenant();
        $this->get($file, $this->as($this->token))->assertNotFound();

        config(['services.support.desk_secret' => null]);
        $this->postJson($reply, ['body' => 'x'], ['x-support-desk-secret' => ''])->assertNotFound();
    }

    public function test_support_desk_answers_every_workspace(): void
    {
        Mail::fake();
        Storage::fake('local');
        config(['services.support.email' => null, 'services.support.agents' => ['agent@example.com']]);
        $make = fn (string $subject) => $this->post('/api/v1/support-tickets', ['subject' => $subject, 'body' => 'Please help',
            'attachment' => UploadedFile::fake()->image('shot.png')], $this->as($this->token))->assertCreated()->json('data');
        $this->createTenant(['owner'], ['name' => 'Alpha Shop']);
        $alphaToken = $this->token;
        $alphaEmail = $this->user->email;
        $first = $make('Sync failed');
        $this->createTenant(['owner'], ['name' => 'Beta Shop']);
        $make('Cannot pay');
        // With no SUPPORT_EMAIL the agents get the mail, with a link to the ticket.
        Mail::assertSent(InvitationMail::class, fn ($m) => $m->hasTo('agent@example.com') && str_ends_with((string) $m->actionUrl, '/support-desk/details?id='.$first['id']));

        // Neither a workspace owner nor an agent whose address is not verified gets in.
        $desk = '/api/v1/support-desk/tickets';
        $this->app['auth']->forgetGuards();
        $this->getJson($desk)->assertUnauthorized();
        $this->getJson($desk, $this->as($this->token))->assertForbidden();
        $this->getJson("{$desk}/{$first['id']}", $this->as($this->token))->assertForbidden();
        $this->postJson("{$desk}/{$first['id']}/messages", ['body' => 'x'], $this->as($this->token))->assertForbidden();
        $this->createTenant();
        $this->user->forceFill(['email' => 'agent@example.com', 'name' => 'Asha', 'is_email_verified' => false])->save();
        $agent = $this->token;
        $this->getJson($desk, $this->as($agent))->assertForbidden();
        $this->getJson('/api/v1/auth/me', $this->as($agent))->assertJsonPath('data.user.is_support_agent', false);

        $this->user->forceFill(['is_email_verified' => true])->save();
        $this->getJson('/api/v1/auth/me', $this->as($agent))->assertJsonPath('data.user.is_support_agent', true);
        $this->getJson($desk, $this->as($agent))->assertOk()->assertJsonPath('pagination.total', 2)->assertJsonPath('counts.open', 2);
        $this->getJson($desk.'?search=alpha', $this->as($agent))->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.workspace.name', 'Alpha Shop')->assertJsonPath('data.0.requester_email', $alphaEmail);
        $seen = $this->getJson("{$desk}/{$first['id']}", $this->as($agent))->assertOk()->assertJsonCount(1, 'data.messages')->json('data');
        $this->get("{$desk}/{$first['id']}/messages/{$seen['messages'][0]['id']}/attachment", $this->as($agent))->assertOk()->assertDownload('shot.png');

        $this->postJson("{$desk}/{$first['id']}/messages", ['body' => 'Try again now', 'resolve' => true], $this->as($agent))->assertCreated()
            ->assertJsonPath('data.status', 'resolved')->assertJsonPath('data.messages.1.author_name', 'Asha')->assertJsonPath('data.messages.1.author_type', 'agent');
        $this->getJson("/api/v1/support-tickets/{$first['id']}", $this->as($alphaToken))->assertJsonPath('data.messages.1.body', 'Try again now')
            ->assertJsonMissingPath('data.workspace');
        // The agent's own workspace still shows only its own tickets.
        $this->getJson('/api/v1/support-tickets', $this->as($agent))->assertJsonPath('pagination.total', 0);
    }

    public function test_device_sessions(): void
    {
        $this->createTenant();
        $other = $this->user->createToken('phone');
        $other->accessToken->forceFill(['user_agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0) AppleWebKit/605 Version/17.0 Safari/604.1'])->save();
        $this->user->createToken('old', ['*'], now()->subDay());
        $stranger = User::create(['name' => 'S', 'email' => 's@example.com', 'password' => 'Password123'])->createToken('x');

        $list = $this->getJson('/api/v1/auth/sessions', $this->authHeaders())->assertOk()->assertJsonCount(2, 'data')->json('data');
        $this->assertTrue($list[0]['is_current']);
        $this->assertSame(['Safari', 'iOS'], [$list[1]['browser'], $list[1]['os']]);

        $this->deleteJson("/api/v1/auth/sessions/{$list[0]['id']}", [], $this->authHeaders())->assertStatus(422);
        $this->deleteJson("/api/v1/auth/sessions/{$stranger->accessToken->id}", [], $this->authHeaders())->assertNotFound();
        $this->deleteJson("/api/v1/auth/sessions/{$list[1]['id']}", [], $this->authHeaders())->assertOk();
        $this->getJson('/api/v1/auth/me', $this->as($other->plainTextToken))->assertUnauthorized();
        $this->user->createToken('third');
        $this->postJson('/api/v1/auth/sessions/revoke-others', [], $this->as($this->token))->assertOk();
        $this->getJson('/api/v1/auth/sessions', $this->authHeaders())->assertJsonCount(1, 'data');
        $this->assertNotNull($stranger->accessToken->fresh());
    }

    public function test_workspace_settings(): void
    {
        $this->createTenant(['owner'], ['industry' => 'RETAIL']);
        $this->getJson('/api/v1/settings/workspace', $this->authHeaders())->assertOk()->assertJsonPath('data.crm_currency', 'INR');
        $this->patchJson('/api/v1/settings/workspace', ['name' => 'New name', 'team_size' => '2-10', 'business_category' => 'ecommerce', 'crm_currency' => 'USD', 'timezone' => 'Asia/Calcutta'], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.timezone', 'Asia/Kolkata')->assertJsonPath('data.name', 'New name');
        $this->assertSame('RETAIL', $this->business->fresh()->industry); // Meta's profile category is untouched
        $this->patchJson('/api/v1/settings/workspace', ['crm_currency' => 'XXX'], $this->authHeaders())->assertStatus(422);
        $this->patchJson('/api/v1/settings/workspace', ['name' => 'Hack'], $this->as($this->member(['operator'])))->assertForbidden();
    }

    public function test_switching_workspace(): void
    {
        [$user, $first] = $this->createTenant();
        $second = Business::create(['name' => 'Second', 'owner_user_id' => $user->id]);
        BusinessUser::create(['business_id' => $second->id, 'user_id' => $user->id, 'roles' => ['operator'], 'accepted_at' => now()]);
        $strange = Business::create(['name' => 'Strange', 'owner_user_id' => $user->id]);

        $login = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'Password123'])->assertOk()
            ->assertJsonPath('data.requires_account_selection', true)->json('data');
        $this->assertEqualsCanonicalizing([$first->id, $second->id], array_column($login['accounts'], 'business_id'));
        $this->postJson('/api/v1/auth/select-account', ['business_id' => $second->id])->assertUnauthorized();
        $this->postJson('/api/v1/auth/select-account', ['business_id' => $strange->id], $this->as($login['token']))->assertForbidden();
        $switched = $this->postJson('/api/v1/auth/select-account', ['business_id' => $second->id], $this->authHeaders($login['token']))
            ->assertOk()->assertJsonPath('data.business.id', $second->id)->assertJsonPath('data.roles', ['operator'])->json('data');
        $this->getJson('/api/v1/auth/me', $this->as($switched['token']))->assertJsonPath('data.business.id', $second->id)->assertJsonCount(2, 'data.accounts');

        // Switching can't skip the other workspace's two-step verification.
        $first->update(['two_factor_enabled' => true, 'two_factor_method' => 'email']);
        $this->postJson('/api/v1/auth/select-account', ['business_id' => $first->id], $this->as($switched['token']))
            ->assertOk()->assertJsonPath('data.requires_2fa', true)->assertJsonMissingPath('data.token');
    }

    public function test_quick_reply_usage_is_counted(): void
    {
        $this->createTenant();
        $id = $this->inTenant(fn () => CannedResponse::create(['title' => 'Hi', 'body' => 'Hello'])->id);
        $this->postJson("/api/v1/canned-responses/{$id}/used", [], $this->authHeaders())->assertOk();
        $this->postJson("/api/v1/canned-responses/{$id}/used", [], $this->authHeaders())->assertJsonPath('data.usage_count', 2);
        $this->getJson('/api/v1/canned-responses?sort=usage_count&order=desc', $this->authHeaders())->assertJsonPath('data.0.usage_count', 2);
    }

    public function test_paused_api_keys_are_refused(): void
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(7)]);
        $token = $this->postJson('/api/v1/connectors/api/tokens', ['name' => 'CRM', 'scopes' => ['contacts:read']], $this->authHeaders())->assertCreated()->json('data');
        $call = fn () => $this->getJson('/api/v1/public/contacts', ['Authorization' => 'Bearer '.$token['token']]);
        $call()->assertOk();
        $this->patchJson("/api/v1/connectors/api/tokens/{$token['id']}", ['is_active' => false], $this->authHeaders())->assertOk()->assertJsonPath('data.status', 'paused');
        $call()->assertUnauthorized()->assertJsonPath('code', 'TOKEN_PAUSED');
        $this->patchJson("/api/v1/connectors/api/tokens/{$token['id']}", ['is_active' => true], $this->authHeaders())->assertOk()->assertJsonPath('data.status', 'active');
        $call()->assertOk();

        $this->inTenant(fn () => ConnectorApiLog::query()->delete());
        foreach ([[200, 100], [200, 300], [404, 20], [500, null]] as [$status, $ms]) {
            $this->inTenant(fn () => ConnectorApiLog::create(['connector_api_token_id' => $token['id'], 'method' => 'GET', 'endpoint' => '/x', 'status_code' => $status, 'response_time_ms' => $ms]));
        }
        $this->getJson('/api/v1/connectors/api/logs/stats', $this->authHeaders())->assertOk()
            ->assertJson(['data' => ['total' => 4, 'success_rate' => 50, 'average_ms' => 140, 'by_class' => ['2xx' => 2, '4xx' => 1, '5xx' => 1]]]);
    }

    public function test_webhook_health_latency_and_resend(): void
    {
        $this->createTenant();
        Http::fake(['ok.test/*' => Http::response('ok'), 'bad.test/*' => Http::response('no', 500)]);
        $hook = $this->inTenant(fn () => ConnectorWebhook::create(['url' => 'https://bad.test/h', 'status' => 'enabled', 'event_types' => ['message.received'], 'secret' => 'whsec_test_secret_value']));
        $health = fn () => $this->getJson('/api/v1/connectors/webhooks', $this->authHeaders())->assertOk()->json('data.0.health');

        $this->assertNull($health());
        $this->postJson("/api/v1/connectors/webhooks/{$hook->id}/test", [], $this->authHeaders())->assertOk();
        $this->assertSame('failing', $health());
        $this->travel(5)->seconds();
        $hook->update(['url' => 'https://ok.test/h']);
        $log = $this->postJson("/api/v1/connectors/webhooks/{$hook->id}/test", [], $this->authHeaders())->assertJsonPath('data.success', true)->json('data');
        $this->assertIsInt($log['response_time_ms']);
        $this->assertSame('healthy', $health());

        Bus::fake();
        $copy = $this->postJson("/api/v1/connectors/webhooks/logs/{$log['id']}/retry", [], $this->authHeaders())->assertOk()->json('data');
        $this->assertNotSame($log['id'], $copy['id']);
        $this->assertSame($log['request_payload'], $copy['request_payload']);
        Bus::assertDispatched(DeliverConnectorWebhook::class, fn ($job) => $job->logId === $copy['id']);
        $this->inTenant(fn () => ConnectorWebhookLog::whereKey($log['id'])->update(['connector_webhook_id' => null]));
        $this->postJson("/api/v1/connectors/webhooks/logs/{$log['id']}/retry", [], $this->authHeaders())->assertStatus(422);
        $this->createTenant();
        $this->postJson("/api/v1/connectors/webhooks/logs/{$log['id']}/retry", [], $this->as($this->token))->assertNotFound();
    }

    public function test_ai_replies_switch_and_rewrite(): void
    {
        $this->createTenant();
        // The real conversation service (its logic is under test) on top of the fakes, and a configured AI client.
        $this->app->bind(ConversationService::class, fn ($app) => new ConversationService($app->make(MessageFormatter::class), $app->make(NotificationService::class), $app->make(WhatsAppCloudService::class)));
        $this->app->instance(ClaudeClient::class, new class extends ClaudeClient
        {
            public static string $system = '';

            public function __construct() {}

            public function isConfigured(): bool
            {
                return true;
            }

            public function complete(string $system, array $messages, int $maxTokens = 1024, ?float $temperature = null): string
            {
                self::$system = $system;

                return "  **Hello**, we'll help.  ";
            }
        });
        $c = $this->makeInbound($this->makeContact(), 'Hi')->conversation_id;
        $switch = fn (bool $on) => $this->patchJson("/api/v1/conversations/{$c}", ['ai_agent_active' => $on], $this->authHeaders());

        $switch(true)->assertStatus(422); // nothing to answer from
        $this->inTenant(function () {
            $kb = KnowledgeBase::create(['name' => 'FAQ']);
            KnowledgeBaseEntry::create(['knowledge_base_id' => $kb->id, 'title' => 'Hours?', 'content' => '9 to 5', 'is_active' => true]);
        });
        $switch(true)->assertOk()->assertJsonPath('data.ai_agent_active', true)->assertJsonPath('data.is_bot_active', false);
        $this->assertNotContains('out.sendText', array_column(self::$sent, 0)); // nothing is sent to the customer

        // Assigning the chat to a person, or a person replying, ends AI replies.
        $this->postJson("/api/v1/conversations/{$c}/assign", ['assignee_id' => $this->user->id], $this->authHeaders())->assertOk()->assertJsonPath('data.ai_agent_active', false);
        $this->postJson("/api/v1/conversations/{$c}/assign", ['assignee_id' => null], $this->authHeaders())->assertOk()->assertJsonPath('data.assignee_id', null);
        $this->postJson("/api/v1/conversations/{$c}/assign", [], $this->authHeaders())->assertStatus(422);
        $switch(true)->assertOk();
        $this->inTenant(fn () => app(ConversationService::class)->claimForSender(Conversation::find($c), $this->user));
        $this->assertFalse($this->inTenant(fn () => Conversation::find($c)->ai_agent_active));
        $switch(true)->assertOk();
        $switch(false)->assertOk()->assertJsonPath('data.ai_agent_active', false);

        $this->postJson('/api/v1/ai/agent/rewrite', ['text' => 'we help', 'tone' => 'friendly'], $this->authHeaders())->assertOk()->assertJsonPath('data.text', "*Hello*, we'll help.");
        $this->postJson('/api/v1/ai/agent/rewrite', ['text' => 'we help', 'tone' => 'angry'], $this->authHeaders())->assertStatus(422);
        $this->assertSame(['professional', 'friendly', 'concise', 'empathetic'], array_keys(AiAgentService::TONES));
    }
}
