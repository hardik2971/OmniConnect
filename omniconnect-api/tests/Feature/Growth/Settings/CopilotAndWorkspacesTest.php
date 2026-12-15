<?php

namespace Tests\Feature\Growth\Settings;

use App\Models\Business;
use App\Models\CopilotThread;
use App\Models\Team;
use App\Services\AI\CopilotService;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Feature\Growth\GrowthTestCase;

class CopilotAndWorkspacesTest extends GrowthTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.anthropic.key' => 'test', 'services.ai.provider' => 'anthropic']);
    }

    private function as(string $token): array
    {
        $this->app['auth']->forgetGuards();

        return $this->authHeaders($token);
    }

    private function prompt(): string
    {
        return collect(self::$sent)->where(0, 'claude.complete')->last()[1];
    }

    private function data(): array
    {
        return json_decode(explode("\nDATA: ", $this->prompt())[1], true);
    }

    public function test_answers_from_the_workspace_and_keeps_the_chat(): void
    {
        $this->createTenant();
        $message = $this->makeInbound($this->makeContact('919800000001', ['name' => 'Asha']), 'Where is my order?');
        $this->inTenant(fn () => $message->conversation()->update(['unread_count' => 2, 'last_message_at' => now(), 'last_message_preview' => 'Where is my order?']));
        $hidden = $this->makeInbound($this->makeContact('919800000002', ['name' => '+91 98000 00002']), 'Hi');
        $this->inTenant(fn () => $hidden->conversation()->update(['last_message_at' => now(), 'last_message_preview' => 'Hi']));

        self::$claudeReply = json_encode(['reply' => 'One chat is waiting.', 'pages' => ['inbox', 'nonsense', 'inbox'], 'chatbot' => null]);
        $thread = $this->postJson('/api/v1/copilot/messages', ['message' => 'Summarize my chats'], $this->authHeaders())->assertOk()
            ->assertJsonPath('data.title', 'Summarize my chats')
            ->assertJsonPath('data.messages.1.content', 'One chat is waiting.')
            ->assertJsonPath('data.messages.1.links', [['label' => 'Team inbox', 'href' => '/inbox']])
            ->assertJsonPath('data.messages.1.chatbot', null)->json('data');

        $data = $this->data();
        $this->assertSame(['inbox', 'overview', 'campaigns', 'contacts', 'deals', 'orders'], array_keys($data));
        $this->assertSame(2, $data['inbox']['unresolved_chats']);
        $this->assertSame('Asha', $data['inbox']['chats'][0]['customer']);
        $this->assertSame('Where is my order?', $data['inbox']['chats'][0]['last_message']);
        $this->assertStringNotContainsString('98000', $this->prompt()); // phone numbers stay here

        // The next question carries the earlier ones.
        self::$claudeReply = 'Plain words, no JSON.';
        $this->postJson('/api/v1/copilot/messages', ['message' => 'And tomorrow?', 'thread_id' => $thread['id']], $this->authHeaders())
            ->assertOk()->assertJsonCount(4, 'data.messages')->assertJsonPath('data.messages.3.content', 'Plain words, no JSON.');
        $turns = collect(self::$sent)->where(0, 'claude.complete')->last()[2];
        $this->assertSame(['Summarize my chats', 'One chat is waiting.', 'And tomorrow?'], array_column($turns, 'content'));

        $this->getJson('/api/v1/copilot/threads', $this->authHeaders())->assertOk()->assertJsonCount(1, 'data');
        $this->deleteJson('/api/v1/copilot/threads/'.$thread['id'], [], $this->authHeaders())->assertOk();
        $this->getJson('/api/v1/copilot/threads/'.$thread['id'], $this->authHeaders())->assertNotFound();
    }

    public function test_a_role_only_gets_its_own_areas(): void
    {
        $this->createTenant(['template_manager']);
        self::$claudeReply = json_encode(['reply' => 'Here you go', 'pages' => ['billing', 'inbox', 'templates'], 'chatbot' => ['goal' => 'Sell shoes']]);
        $this->postJson('/api/v1/copilot/messages', ['message' => 'Show sales'], $this->authHeaders())->assertOk()
            ->assertJsonPath('data.messages.1.links', [['label' => 'Your templates', 'href' => '/campaigns/templates/your']])
            ->assertJsonPath('data.messages.1.chatbot', null);
        $this->assertSame([], $this->data());
        $this->assertStringContainsString('CAN_DRAFT_CHATBOT: false', $this->prompt());

        $this->createTenant(['operator']);
        $this->postJson('/api/v1/copilot/messages', ['message' => 'Chats?'], $this->as($this->token))->assertOk();
        $this->assertSame(['inbox', 'deals'], array_keys($this->data()));

        $this->createTenant(['automation_manager']);
        $this->postJson('/api/v1/copilot/messages', ['message' => 'A sales bot'], $this->as($this->token))->assertOk()
            ->assertJsonPath('data.messages.1.chatbot.goal', 'Sell shoes');
    }

    public function test_chats_are_private_and_limits_hold(): void
    {
        $this->createTenant();
        self::$claudeReply = json_encode(['reply' => 'Hi']);
        $id = $this->postJson('/api/v1/copilot/messages', ['message' => 'Hello'], $this->authHeaders())->json('data.id');

        $this->createTenant();
        $other = $this->as($this->token);
        $this->getJson("/api/v1/copilot/threads/{$id}", $other)->assertNotFound();
        $this->deleteJson("/api/v1/copilot/threads/{$id}", [], $other)->assertNotFound();
        $this->postJson('/api/v1/copilot/messages', ['message' => 'x', 'thread_id' => $id], $other)->assertNotFound();
        $this->postJson('/api/v1/copilot/messages', ['message' => '   '], $other)->assertStatus(422);

        // Nothing is kept of a question that got no answer.
        self::$claudeReply = '{"reply": ';
        $this->postJson('/api/v1/copilot/messages', ['message' => 'Broken'], $other)->assertStatus(502);
        $this->assertSame(1, CopilotThread::withoutGlobalScopes()->count());

        for ($i = 0; $i < CopilotService::DAILY_LIMIT; $i++) {
            RateLimiter::hit('copilot:'.$this->user->id, 86400);
        }
        $this->postJson('/api/v1/copilot/messages', ['message' => 'More'], $other)->assertStatus(429);

        $this->business->update(['trial_ends_at' => now()->subDay()]);
        $this->postJson('/api/v1/copilot/messages', ['message' => 'More'], $other)->assertStatus(402);

        config(['services.anthropic.key' => null, 'services.openai.key' => null]);
        $this->business->update(['trial_ends_at' => now()->addDay()]);
        $this->postJson('/api/v1/copilot/messages', ['message' => 'More'], $other)->assertStatus(501);
    }

    public function test_another_workspace_shares_the_trial(): void
    {
        [$user, $first, $token] = $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(3)]);
        $res = $this->postJson('/api/v1/auth/accounts', ['name' => ' Second shop ', 'business_category' => 'ecommerce', 'team_size' => '2-10', 'timezone' => 'Asia/Calcutta'], $this->authHeaders())
            ->assertCreated()->assertJsonPath('data.business.name', 'Second shop')->assertJsonPath('data.roles', ['owner'])->assertJsonCount(2, 'data.accounts')->json('data');

        $second = Business::find($res['business']['id']);
        $this->assertSame(['ecommerce', '2-10', 'Asia/Kolkata'], [$second->business_category, $second->team_size, $second->timezone]);
        $this->assertTrue($second->trial_ends_at->equalTo($first->fresh()->trial_ends_at));
        $this->assertSame(1, Team::withoutGlobalScopes()->where('business_id', $second->id)->count());
        $this->getJson('/api/v1/auth/me', $this->as($token))->assertUnauthorized();
        $this->getJson('/api/v1/contacts', $this->as($res['token']))->assertOk()->assertJsonCount(0, 'data');

        // With the trial over, the next one needs a plan of its own.
        Business::where('owner_user_id', $user->id)->update(['trial_ends_at' => now()->subDay()]);
        $third = $this->postJson('/api/v1/auth/accounts', ['name' => 'Third'], $this->as($res['token']))->assertCreated()->json('data');
        $this->assertTrue(Business::find($third['business']['id'])->trial_ends_at->isPast());

        $this->postJson('/api/v1/auth/accounts', ['name' => ''], $this->as($third['token']))->assertJsonValidationErrors('name');
        $this->postJson('/api/v1/auth/accounts', ['name' => 'X', 'team_size' => 'many'], $this->as($third['token']))->assertJsonValidationErrors('team_size');
    }

    public function test_workspace_count_is_capped_and_a_team_member_gets_one_trial(): void
    {
        [$user] = $this->createTenant(['operator']);
        Business::where('owner_user_id', $user->id)->update(['owner_user_id' => null]); // invited to someone else's workspace
        $own = $this->postJson('/api/v1/auth/accounts', ['name' => 'Mine'], $this->authHeaders())->assertCreated()->json('data');
        $this->assertTrue(Business::find($own['business']['id'])->trial_ends_at->gt(now()->addDays(13)));

        for ($i = 1; $i < 10; $i++) {
            Business::create(['name' => "W{$i}", 'owner_user_id' => $user->id]);
        }
        $this->postJson('/api/v1/auth/accounts', ['name' => 'Eleven'], $this->as($own['token']))->assertJsonValidationErrors('name');
    }

    public function test_language_is_saved_on_the_profile(): void
    {
        $this->createTenant(['operator']);
        $this->patchJson('/api/v1/users/me', ['language' => 'hi'], $this->authHeaders())->assertOk()->assertJsonPath('data.language', 'hi');
        $this->getJson('/api/v1/auth/me', $this->as($this->token))->assertJsonPath('data.user.language', 'hi');
        $this->patchJson('/api/v1/users/me', ['language' => 'xx'], $this->authHeaders())->assertStatus(422);
    }

    public function test_limits_count_per_route(): void
    {
        $this->createTenant();
        self::$claudeReply = json_encode(['reply' => 'Hi']);
        for ($i = 0; $i < 15; $i++) {
            $this->postJson('/api/v1/copilot/messages', ['message' => 'Hello'], $this->authHeaders())->assertOk();
        }
        $this->postJson('/api/v1/copilot/messages', ['message' => 'Hello'], $this->authHeaders())->assertStatus(429);
        $this->postJson('/api/v1/auth/accounts', ['name' => 'Other'], $this->authHeaders())->assertCreated();
    }
}
