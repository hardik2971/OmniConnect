<?php

namespace Tests\Feature\Growth\AI;

use App\Exceptions\AiProviderKeyException;
use App\Models\AiProviderKey;
use App\Models\AiUsageLog;
use App\Models\BusinessUser;
use App\Models\User;
use App\Services\AI\AiAgentService;
use App\Services\AI\AiProviderResolver;
use App\Services\AI\ClaudeClient;
use App\Services\Phone\PhoneAgent;
use App\Support\Tenant;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Growth\GrowthTestCase;

class AiProvidersTest extends GrowthTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Use the real client (GrowthTestCase binds a fake one).
        $this->app->forgetInstance(ClaudeClient::class);
        config([
            'services.ai.provider' => null,
            'services.anthropic.key' => 'sk-platform', 'services.anthropic.model' => 'claude-platform',
            'services.openai.key' => null, 'services.openai.base_url' => null,
        ]);
        $this->createTenant();
    }

    private function openAiModels(): array
    {
        return ['data' => [['id' => 'gpt-4o'], ['id' => 'gpt-4o-mini'], ['id' => 'text-embedding-3-small'], ['id' => 'whisper-1']]];
    }

    private function chat(string $feature = 'inbox'): string
    {
        return $this->inTenant(fn () => app(ClaudeClient::class)->for($feature)->complete('Be brief.', [['role' => 'user', 'content' => 'Hi']], 50));
    }

    private function addKey(string $provider, string $key, array $extra = []): TestResponse
    {
        return $this->putJson("/api/v1/ai-providers/$provider", ['api_key' => $key] + $extra, $this->authHeaders());
    }

    public function test_only_administrators_manage_ai_providers(): void
    {
        $operatorToken = $this->memberToken(['operator']);

        $this->getJson('/api/v1/ai-providers', $this->authHeaders($operatorToken))->assertForbidden();
        $this->putJson('/api/v1/ai-providers/openai', ['api_key' => 'sk-test-12345678'], $this->authHeaders($operatorToken))->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/ai-providers', $this->authHeaders())->assertOk()
            ->assertJsonCount(8, 'data.providers')
            ->assertJsonPath('data.settings.default_provider', null)
            ->assertJsonPath('data.platform_available', true);
        $this->putJson('/api/v1/ai-providers/nope', ['api_key' => 'sk-test-12345678'], $this->authHeaders())->assertNotFound();
    }

    public function test_saving_a_key_checks_it_stores_it_encrypted_and_never_returns_it(): void
    {
        Http::fake(['api.openai.com/v1/models' => Http::response($this->openAiModels())]);

        $res = $this->addKey('openai', 'sk-own-secret-abcd', ['default_model' => 'gpt-4o'])->assertOk()
            ->assertJsonPath('data.connected', true)
            ->assertJsonPath('data.key_masked', '••••abcd')
            ->assertJsonPath('data.default_model', 'gpt-4o')
            ->assertJsonPath('data.models', ['gpt-4o', 'gpt-4o-mini'])
            ->assertJsonPath('data.models_source', 'provider');
        $this->assertStringNotContainsString('sk-own-secret', $res->getContent());
        $this->assertStringNotContainsString('sk-own-secret', $this->getJson('/api/v1/ai-providers', $this->authHeaders())->getContent());

        $raw = DB::table('ai_provider_keys')->value('api_key');
        $this->assertNotSame('sk-own-secret-abcd', $raw);
        $this->assertStringNotContainsString('sk-own-secret', $raw);
        $this->assertSame('sk-own-secret-abcd', $this->inTenant(fn () => AiProviderKey::first()->api_key));
        // The first key becomes the workspace's default provider.
        $this->getJson('/api/v1/ai-providers', $this->authHeaders())->assertJsonPath('data.settings.default_provider', 'openai');
        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer sk-own-secret-abcd'));
    }

    public function test_a_rejected_key_is_not_saved(): void
    {
        Http::fake(['api.openai.com/v1/models' => Http::response(['error' => ['message' => 'Incorrect API key provided']], 401)]);

        $this->addKey('openai', 'sk-bad-key-0000')->assertStatus(422)->assertJsonValidationErrors('api_key');
        $this->assertSame(0, DB::table('ai_provider_keys')->count());
    }

    public function test_ai_calls_use_the_workspace_openai_key_and_record_tokens(): void
    {
        Http::fake([
            'api.openai.com/v1/models' => Http::response($this->openAiModels()),
            'api.openai.com/v1/chat/completions' => Http::response([
                'model' => 'gpt-4o-2024-08-06', 'choices' => [['message' => ['content' => ' Hello ']]],
                'usage' => ['prompt_tokens' => 12, 'completion_tokens' => 3],
            ]),
        ]);
        $this->addKey('openai', 'sk-own-1234', ['default_model' => 'gpt-4o'])->assertOk();

        $this->assertSame('Hello', $this->chat('inbox'));

        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.openai.com/v1/chat/completions'
            && $r->hasHeader('Authorization', 'Bearer sk-own-1234') && $r['model'] === 'gpt-4o' && $r['max_completion_tokens'] === 50);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'anthropic.com'));
        $log = $this->inTenant(fn () => AiUsageLog::sole());
        $this->assertSame(['openai', 'gpt-4o-2024-08-06', 'inbox', true, 12, 3, 'ok'],
            [$log->provider, $log->model, $log->feature, $log->own_key, $log->input_tokens, $log->output_tokens, $log->status]);
    }

    public function test_anthropic_own_key_uses_the_messages_api(): void
    {
        Http::fake([
            'api.anthropic.com/v1/models*' => Http::response(['data' => [['id' => 'claude-own-model']]]),
            'api.anthropic.com/v1/messages' => Http::response([
                'model' => 'claude-own-model', 'content' => [['type' => 'text', 'text' => 'Hi there']],
                'usage' => ['input_tokens' => 20, 'output_tokens' => 4],
            ]),
        ]);
        $this->addKey('anthropic', 'sk-ant-own-9999')->assertOk()->assertJsonPath('data.models', ['claude-own-model']);
        $this->putJson('/api/v1/ai-providers/anthropic', ['default_model' => 'claude-own-model'], $this->authHeaders())->assertOk();

        $this->assertSame('Hi there', $this->chat('copilot'));

        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.anthropic.com/v1/messages'
            && $r->hasHeader('x-api-key', 'sk-ant-own-9999') && $r['model'] === 'claude-own-model' && $r['system'] === 'Be brief.');
        Http::assertNotSent(fn (Request $r) => $r->hasHeader('x-api-key', 'sk-platform'));
        $this->assertTrue($this->inTenant(fn () => AiUsageLog::sole()->own_key));
    }

    public function test_gemini_and_other_providers_use_their_openai_compatible_endpoints(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/openai/models' => Http::response(['data' => [['id' => 'models/gemini-2.5-flash'], ['id' => 'models/text-embedding-004']]]),
            'generativelanguage.googleapis.com/v1beta/openai/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => 'gemini ok']]], 'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 2],
            ]),
            'api.groq.com/openai/v1/models' => Http::response(['data' => [['id' => 'llama-3.3-70b-versatile']]]),
            'openrouter.ai/api/v1/key' => Http::response(['data' => ['label' => 'x']]),
            'openrouter.ai/api/v1/models' => Http::response(['data' => [['id' => 'openai/gpt-4o-mini']]]),
        ]);

        $this->addKey('gemini', 'AIza-own-key-1')->assertOk()->assertJsonPath('data.models', ['gemini-2.5-flash']);
        $this->assertSame('gemini ok', $this->chat());
        Http::assertSent(fn (Request $r) => $r->url() === 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions'
            && $r->hasHeader('Authorization', 'Bearer AIza-own-key-1') && $r['model'] === 'gemini-2.5-flash'
            && $r['max_tokens'] === 50 && ! isset($r['max_completion_tokens']));

        $this->addKey('groq', 'gsk-own-key-1')->assertOk()->assertJsonPath('data.models', ['llama-3.3-70b-versatile']);
        // OpenRouter's model list is public: the key is checked on /key.
        $this->addKey('openrouter', 'sk-or-own-key-1')->assertOk();
        Http::assertSent(fn (Request $r) => $r->url() === 'https://openrouter.ai/api/v1/key' && $r->hasHeader('Authorization', 'Bearer sk-or-own-key-1'));
    }

    public function test_workspaces_without_an_enabled_key_use_the_platform_key(): void
    {
        Http::fake([
            'api.openai.com/v1/models' => Http::response($this->openAiModels()),
            'api.anthropic.com/v1/messages' => Http::response(['content' => [['type' => 'text', 'text' => 'platform']], 'usage' => ['input_tokens' => 7, 'output_tokens' => 1]]),
        ]);

        $this->assertSame('platform', $this->chat());
        Http::assertSent(fn (Request $r) => $r->hasHeader('x-api-key', 'sk-platform') && $r['model'] === 'claude-platform');
        $this->assertFalse($this->inTenant(fn () => AiUsageLog::sole()->own_key));

        // A switched-off key falls back to the platform.
        $this->addKey('openai', 'sk-own-1234', ['is_enabled' => false])->assertOk()->assertJsonPath('data.is_enabled', false);
        $this->assertNull(app(AiProviderResolver::class)->ownTarget($this->business->id, 'inbox'));
        $this->assertSame('platform', $this->chat());

        // "Platform AI" as the default also keeps the platform key.
        $this->putJson('/api/v1/ai-providers/openai', ['is_enabled' => true], $this->authHeaders())->assertOk();
        $this->putJson('/api/v1/ai-providers/settings', ['default_provider' => null], $this->authHeaders())->assertOk();
        $this->assertNull(app(AiProviderResolver::class)->ownTarget($this->business->id, 'inbox'));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'chat/completions'));
    }

    public function test_feature_overrides_pick_another_provider_and_model(): void
    {
        Http::fake([
            'api.openai.com/v1/models' => Http::response($this->openAiModels()),
            'api.anthropic.com/v1/models*' => Http::response(['data' => [['id' => 'claude-x']]]),
        ]);
        $this->addKey('openai', 'sk-own-1234')->assertOk();
        $this->addKey('anthropic', 'sk-ant-own-1')->assertOk();

        $this->putJson('/api/v1/ai-providers/settings', ['feature_overrides' => ['copilot' => ['provider' => 'groq']]], $this->authHeaders())
            ->assertStatus(422);
        $this->putJson('/api/v1/ai-providers/settings', ['feature_overrides' => ['nope' => ['provider' => 'openai']]], $this->authHeaders())
            ->assertStatus(422);
        $this->putJson('/api/v1/ai-providers/settings', [
            'default_provider' => 'openai',
            'feature_overrides' => ['copilot' => ['provider' => 'anthropic', 'model' => 'claude-x'], 'flows' => null],
        ], $this->authHeaders())->assertOk()->assertJsonPath('data.feature_overrides.copilot.provider', 'anthropic');

        $resolver = app(AiProviderResolver::class);
        $copilot = $resolver->ownTarget($this->business->id, 'copilot');
        $this->assertSame(['anthropic', 'claude-x'], [$copilot->provider, $copilot->model]);
        $inbox = $resolver->ownTarget($this->business->id, 'inbox');
        $this->assertSame(['openai', 'gpt-4o-mini'], [$inbox->provider, $inbox->model]);

        // Disconnecting a provider removes it from the overrides and the default.
        $this->deleteJson('/api/v1/ai-providers/anthropic', [], $this->authHeaders())->assertOk();
        $this->assertSame('openai', $resolver->ownTarget($this->business->id, 'copilot')->provider);
    }

    public function test_an_own_key_failure_is_reported_and_never_falls_back_to_the_platform(): void
    {
        Http::fake([
            'api.openai.com/v1/models' => Http::response($this->openAiModels()),
            'api.openai.com/v1/chat/completions' => Http::response(['error' => ['message' => 'Incorrect API key provided']], 401),
        ]);
        $this->addKey('openai', 'sk-own-1234')->assertOk();

        try {
            $this->chat();
            $this->fail('Expected AiProviderKeyException');
        } catch (AiProviderKeyException $e) {
            $this->assertStringContainsString('Your OpenAI key was rejected', $e->getMessage());
            $this->assertSame(502, $e->status);
        }
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'anthropic.com'));
        $this->getJson('/api/v1/ai-providers', $this->authHeaders())
            ->assertJsonPath('data.providers.0.last_error', fn ($v) => str_contains((string) $v, 'rejected'));
        $this->assertTrue(collect(self::$sent)->contains(fn ($s) => $s[0] === 'notify' && $s[4] === 'OpenAI key needs attention'));
        $log = $this->inTenant(fn () => AiUsageLog::sole());
        $this->assertSame(['error', true], [$log->status, $log->own_key]);

        // Through the API the workspace gets the clear message (not a generic one, never a 401).
        $this->postJson('/api/v1/ai/agent/rewrite', ['text' => 'hi', 'tone' => 'friendly'], $this->authHeaders())
            ->assertStatus(502)->assertJsonPath('message', fn ($m) => str_contains($m, 'Your OpenAI key was rejected'));
    }

    public function test_quota_errors_say_so(): void
    {
        $e = ClaudeClient::ownKeyError('Groq', 'llama', 429, 'Rate limit reached');
        $this->assertSame(429, $e->status);
        $this->assertStringContainsString('rate limit or has run out of credit', $e->getMessage());
    }

    public function test_test_key_reports_a_key_that_stopped_working(): void
    {
        Http::fakeSequence('api.openai.com/v1/models')
            ->push($this->openAiModels())
            ->push(['error' => ['message' => 'Invalid key']], 401);
        $this->addKey('openai', 'sk-own-1234')->assertOk();

        $this->postJson('/api/v1/ai-providers/openai/test', [], $this->authHeaders())->assertOk()
            ->assertJsonPath('data.ok', false)
            ->assertJsonPath('data.provider.last_test_ok', false);
    }

    public function test_keys_and_usage_are_isolated_per_workspace(): void
    {
        Http::fake([
            'api.openai.com/v1/models' => Http::response($this->openAiModels()),
            'api.openai.com/v1/chat/completions' => Http::response(['choices' => [['message' => ['content' => 'own']]], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1]]),
            'api.anthropic.com/v1/messages' => Http::response(['content' => [['type' => 'text', 'text' => 'platform']]]),
        ]);
        $this->addKey('openai', 'sk-own-1234')->assertOk();
        $this->chat();
        $businessA = $this->business;

        $this->createTenant();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/ai-providers', $this->authHeaders())->assertOk()
            ->assertJsonPath('data.providers.0.connected', false)
            ->assertJsonPath('data.settings.default_provider', null);
        $this->getJson('/api/v1/ai-providers/usage', $this->authHeaders())->assertJsonPath('data.totals.calls', 0);
        $this->deleteJson('/api/v1/ai-providers/openai', [], $this->authHeaders())->assertNotFound();
        $this->assertSame('platform', $this->chat());
        $this->assertNull(app(AiProviderResolver::class)->ownTarget($this->business->id));
        $this->assertNotNull(app(AiProviderResolver::class)->ownTarget($businessA->id));
    }

    public function test_usage_report_totals_by_day_feature_and_model(): void
    {
        $this->inTenant(function () {
            AiUsageLog::create(['provider' => 'openai', 'model' => 'gpt-4o', 'feature' => 'inbox', 'own_key' => true, 'input_tokens' => 100, 'output_tokens' => 10]);
            AiUsageLog::create(['provider' => 'openai', 'model' => 'gpt-4o', 'feature' => 'copilot', 'own_key' => true, 'input_tokens' => 50, 'output_tokens' => 5]);
            AiUsageLog::create(['provider' => 'anthropic', 'model' => 'claude-platform', 'feature' => 'inbox', 'own_key' => false, 'input_tokens' => 30, 'output_tokens' => 3, 'status' => 'error']);
            $old = AiUsageLog::create(['provider' => 'openai', 'model' => 'gpt-4o', 'feature' => 'inbox', 'own_key' => true, 'input_tokens' => 999, 'output_tokens' => 999]);
            $old->forceFill(['created_at' => now()->subMonths(2)])->save();
        });

        $res = $this->getJson('/api/v1/ai-providers/usage', $this->authHeaders())->assertOk()
            ->assertJsonPath('data.month', now('UTC')->format('Y-m'))
            ->assertJsonPath('data.totals.calls', 3)
            ->assertJsonPath('data.totals.errors', 1)
            ->assertJsonPath('data.totals.input_tokens', 180)
            ->assertJsonPath('data.totals.output_tokens', 18)
            ->assertJsonPath('data.totals.own_key.input_tokens', 150)
            ->assertJsonPath('data.totals.platform.calls', 1)
            ->assertJsonPath('data.by_feature.0.feature', 'inbox')
            ->assertJsonPath('data.by_feature.0.calls', 2)
            ->assertJsonPath('data.by_model.0.model', 'gpt-4o');
        $today = collect($res->json('data.by_day'))->firstWhere('date', now('UTC')->toDateString());
        $this->assertSame(180, $today['input_tokens']);
        $this->getJson('/api/v1/ai-providers/usage?month=bad', $this->authHeaders())->assertStatus(422);
    }

    public function test_own_key_replies_are_not_capped_by_the_plan_and_ai_is_enabled_without_a_platform_key(): void
    {
        config(['services.anthropic.key' => null]);
        $this->getJson('/api/v1/auth/me', $this->authHeaders())->assertJsonPath('data.features.ai_enabled', false);
        $this->assertFalse(AiAgentService::usesOwnKey($this->business->id));
        $this->assertFalse(app(PhoneAgent::class)->isAllowed($this->business->id));

        Http::fake(['api.openai.com/v1/models' => Http::response($this->openAiModels())]);
        $this->addKey('openai', 'sk-own-1234')->assertOk();

        $this->getJson('/api/v1/auth/me', $this->authHeaders())->assertJsonPath('data.features.ai_enabled', true);
        $this->assertTrue(AiAgentService::usesOwnKey($this->business->id));
        $this->assertTrue(app(PhoneAgent::class)->isAllowed($this->business->id));
        $this->assertTrue(Tenant::run($this->business->id, fn () => AiAgentService::isConfigured()));
    }

    /** A second member of the current business with $roles; returns their token. */
    private function memberToken(array $roles): string
    {
        $user = User::create(['name' => 'Member', 'email' => uniqid('m').'@example.com', 'password' => 'Password123', 'is_email_verified' => true]);
        BusinessUser::create(['business_id' => $this->business->id, 'user_id' => $user->id, 'roles' => $roles, 'accepted_at' => now()]);
        $plain = $user->createToken('test');
        $plain->accessToken->forceFill(['business_id' => $this->business->id])->save();

        return $plain->plainTextToken;
    }
}
