<?php

namespace Tests\Feature\Core;

use App\Services\AI\ClaudeClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiProviderTest extends TestCase
{
    public function test_openai_is_used_when_only_an_openai_key_is_set(): void
    {
        config(['services.ai.provider' => null, 'services.anthropic.key' => null, 'services.openai.key' => 'sk-test', 'services.openai.model' => 'gpt-test']);
        Http::fake(['api.openai.com/*' => Http::response(['choices' => [['message' => ['content' => ' Hello from OpenAI ']]]])]);

        $client = app(ClaudeClient::class);
        $this->assertSame('openai', $client->provider());
        $this->assertTrue($client->isConfigured());
        $this->assertSame('Hello from OpenAI', $client->complete('Be brief.', [['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Hi']]]], 50));

        Http::assertSent(fn ($r) => $r->url() === ClaudeClient::OPENAI_ENDPOINT
            && $r->hasHeader('Authorization', 'Bearer sk-test')
            && $r['model'] === 'gpt-test'
            && $r['max_completion_tokens'] === 50
            && $r['messages'] === [['role' => 'system', 'content' => 'Be brief.'], ['role' => 'user', 'content' => 'Hi']]);
    }

    public function test_explicit_provider_wins_and_missing_key_reports_unconfigured(): void
    {
        config(['services.ai.provider' => 'openai', 'services.anthropic.key' => 'sk-ant', 'services.openai.key' => null]);
        $client = app(ClaudeClient::class);
        $this->assertSame('openai', $client->provider());
        $this->assertFalse($client->isConfigured());

        config(['services.ai.provider' => null]);
        $this->assertSame('anthropic', $client->provider());
        $this->assertTrue($client->isConfigured());
    }
    public function test_openai_compatible_free_provider_uses_base_url_and_max_tokens(): void
    {
        config(['services.ai.provider' => 'openai', 'services.openai.key' => 'gm-test', 'services.openai.model' => 'gemini-2.5-flash',
            'services.openai.base_url' => 'https://generativelanguage.googleapis.com/v1beta/openai/']);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['choices' => [['message' => ['content' => 'ok']]]])]);

        $this->assertSame('ok', app(ClaudeClient::class)->complete('', [['role' => 'user', 'content' => 'Hi']], 64));

        Http::assertSent(fn ($r) => $r->url() === 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions'
            && $r['max_tokens'] === 64 && ! isset($r['max_completion_tokens'])
            && $r['messages'] === [['role' => 'user', 'content' => 'Hi']]);
    }
}
