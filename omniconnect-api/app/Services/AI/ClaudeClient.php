<?php

namespace App\Services\AI;

use App\Exceptions\AiProviderKeyException;
use App\Exceptions\ServiceUnavailableException;
use App\Models\AiProviderKey;
use App\Models\AiUsageLog;
use App\Models\Business;
use App\Services\Notifications\NotificationService;
use App\Support\Tenant;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * The single LLM client shared by every AI feature (inbox, AI agents, voice bots, copilot, flows, copywriter).
 *
 * Which provider, key and model a call uses comes from AiProviderResolver: the workspace's own key when it
 * set one up in Settings → AI providers, otherwise the platform's key (AI_PROVIDER / ANTHROPIC_* / OPENAI_*).
 * Callers tag the call with ->for('<feature>') and always pass Anthropic-style input (a system prompt +
 * user/assistant messages) and get plain text back. Every call in a workspace is logged with its tokens.
 * Calls on the workspace's own keys respect its spending limits (AiSpendLimits).
 */
class ClaudeClient
{
    public const ENDPOINT = 'https://api.anthropic.com/v1/messages';

    public const OPENAI_ENDPOINT = 'https://api.openai.com/v1/chat/completions';

    /** Figures of the last call, as far as the provider reports them. @var array{model?: ?string, input_tokens?: ?int, output_tokens?: ?int} */
    public array $usage = [];

    /** Seconds to wait for an answer. */
    public int $timeout = 90;

    /** AI feature this client is used for (AiProviderCatalog::FEATURES key); picks per-feature overrides and tags usage. */
    public ?string $feature = null;

    /** Where the last call went. */
    public ?AiTarget $target = null;

    public function for(string $feature): static
    {
        $this->feature = $feature;

        return $this;
    }

    /** OpenAI-compatible chat endpoint: OpenAI by default, or OPENAI_BASE_URL (Gemini, Groq, OpenRouter, Ollama…). */
    public static function openAiEndpoint(): string
    {
        $base = rtrim((string) config('services.openai.base_url'), '/');

        return $base === '' ? self::OPENAI_ENDPOINT : $base.'/chat/completions';
    }

    /** The platform's provider (anthropic | openai). */
    public function provider(): string
    {
        return AiProviderResolver::platformProvider();
    }

    /** True when this workspace (or, outside a workspace, the platform) can run AI calls. */
    public function isConfigured(): bool
    {
        return app(AiProviderResolver::class)->resolve($this->feature) !== null;
    }

    /**
     * @param  array<int, array{role: 'user'|'assistant', content: string|array}>  $messages
     * @return string The text of the reply.
     *
     * @throws ServiceUnavailableException when no API key is configured or the API fails
     *                                     (AiProviderKeyException when it was the workspace's own key).
     */
    public function complete(string $system, array $messages, int $maxTokens = 1024, ?float $temperature = null): string
    {
        $this->usage = [];
        $target = $this->target = app(AiProviderResolver::class)->resolve($this->feature);
        if (! $target) {
            throw new ServiceUnavailableException('AI features are not configured on this server (missing '
                .($this->provider() === 'openai' ? 'OPENAI_API_KEY' : 'ANTHROPIC_API_KEY').').');
        }
        // The workspace's own spending limits: at 100% nothing is sent to the provider.
        if ($target->ownKey && ($businessId = Tenant::id())) {
            app(AiSpendLimits::class)->assertAllowed($businessId, $target);
        }

        return $this->run($target, $system, $messages, $maxTokens, $temperature);
    }

    /** Runs one call on an explicit target (also used by "Test key"). */
    public function run(AiTarget $target, string $system, array $messages, int $maxTokens = 1024, ?float $temperature = null): string
    {
        $this->usage = [];
        $this->target = $target;
        $started = microtime(true);
        try {
            $text = $target->driver === 'anthropic'
                ? $this->completeWithAnthropic($target, $system, $messages, $maxTokens, $temperature)
                : $this->completeWithOpenAi($target, $system, $messages, $maxTokens, $temperature);
        } catch (ServiceUnavailableException $e) {
            $this->record($target, $started, $e->getMessage());
            if ($target->ownKey) {
                $this->flagKey($target, $e->getMessage());
            }
            throw $e;
        }
        $this->record($target, $started);
        if ($target->ownKey && $target->keyId) {
            AiProviderKey::withoutGlobalScopes()->whereKey($target->keyId)->whereNotNull('last_error')
                ->update(['last_error' => null, 'last_error_at' => null]);
        }
        if ($target->ownKey && ($businessId = Tenant::id())) {
            app(AiSpendLimits::class)->afterCall($businessId, $target);
        }

        return $text;
    }

    /** Some models don't take a temperature: ask again without it instead of failing. */
    private static function post(PendingRequest $http, string $url, array $body): Response
    {
        $response = $http->post($url, $body);
        if ($response->status() === 400 && isset($body['temperature']) && str_contains(strtolower($response->body()), 'temperature')) {
            unset($body['temperature']);
            $response = $http->post($url, $body);
        }

        return $response;
    }

    private function completeWithAnthropic(AiTarget $t, string $system, array $messages, int $maxTokens, ?float $temperature): string
    {
        try {
            $response = self::post(Http::withHeaders([
                'x-api-key' => $t->key,
                'anthropic-version' => '2023-06-01',
            ])->acceptJson()->timeout($this->timeout), rtrim($t->baseUrl, '/').'/messages', array_filter([
                'model' => $t->model,
                'max_tokens' => $maxTokens,
                'system' => $system !== '' ? $system : null,
                'messages' => $messages,
                'temperature' => $temperature,
            ], fn ($v) => $v !== null));
        } catch (ConnectionException) {
            throw $this->unreachable($t);
        }

        $this->throwIfFailed($t, $response);
        $this->usage = ['model' => $response->json('model') ?? $t->model, 'input_tokens' => $response->json('usage.input_tokens'), 'output_tokens' => $response->json('usage.output_tokens')];

        return trim(collect($response->json('content', []))
            ->where('type', 'text')
            ->pluck('text')
            ->implode("\n"));
    }

    private function completeWithOpenAi(AiTarget $t, string $system, array $messages, int $maxTokens, ?float $temperature): string
    {
        $endpoint = rtrim($t->baseUrl, '/').'/chat/completions';
        // OpenAI itself requires max_completion_tokens; compatible providers expect max_tokens.
        $limitField = str_starts_with($endpoint, 'https://api.openai.com/') ? 'max_completion_tokens' : 'max_tokens';

        $chat = $system !== '' ? [['role' => 'system', 'content' => $system]] : [];
        foreach ($messages as $message) {
            $chat[] = ['role' => $message['role'], 'content' => self::flattenContent($message['content'])];
        }

        try {
            $response = self::post(Http::withToken($t->key)->acceptJson()->timeout($this->timeout), $endpoint, [
                'model' => $t->model,
                $limitField => $maxTokens,
                'messages' => $chat,
            ] + ($temperature === null ? [] : ['temperature' => $temperature]));
        } catch (ConnectionException) {
            throw $this->unreachable($t);
        }

        $this->throwIfFailed($t, $response);
        $this->usage = ['model' => $response->json('model') ?? $t->model, 'input_tokens' => $response->json('usage.prompt_tokens'), 'output_tokens' => $response->json('usage.completion_tokens')];

        return trim((string) $response->json('choices.0.message.content', ''));
    }

    private function unreachable(AiTarget $t): ServiceUnavailableException
    {
        return $t->ownKey
            ? new AiProviderKeyException('Could not reach '.$t->label().'. Please try again.', 502, $t->provider)
            : new ServiceUnavailableException('Could not reach the AI service. Please try again.', 502);
    }

    private function throwIfFailed(AiTarget $t, Response $response): void
    {
        if (! $response->failed()) {
            return;
        }
        // OpenAI/Anthropic: {error:{message}}; Gemini's OpenAI endpoint: [{error:{message}}]; some: {message}.
        $detail = $response->json('error.message') ?? $response->json('0.error.message') ?? $response->json('message') ?? 'HTTP '.$response->status();
        $detail = mb_substr(is_string($detail) ? $detail : json_encode($detail), 0, 300);
        if (! $t->ownKey) {
            throw new ServiceUnavailableException('The AI service rejected the request: '.$detail, $response->status() === 429 ? 429 : 502);
        }

        throw self::ownKeyError($t->label(), $t->model, $response->status(), $detail, $t->provider);
    }

    /** A clear message for a failure of the workspace's own key. Never a 401: that would sign the user out. */
    public static function ownKeyError(string $label, ?string $model, int $status, string $detail, ?string $provider = null): AiProviderKeyException
    {
        return match (true) {
            in_array($status, [401, 403], true) => new AiProviderKeyException(
                "Your {$label} key was rejected ({$detail}). Check or replace it in Settings → AI providers.", 502, $provider),
            in_array($status, [402, 429], true) => new AiProviderKeyException(
                "Your {$label} key hit its rate limit or has run out of credit ({$detail}).", 429, $provider),
            $status === 404 || ($status === 400 && $model && str_contains(strtolower($detail), 'model')) => new AiProviderKeyException(
                "{$label} could not use the model \"{$model}\" ({$detail}). Choose another model in Settings → AI providers.", 502, $provider),
            default => new AiProviderKeyException("{$label} returned an error: {$detail}", 502, $provider),
        };
    }

    /** One row per call in a workspace. Never breaks the AI call. */
    private function record(AiTarget $t, float $started, ?string $error = null): void
    {
        $businessId = Tenant::id();
        if (! $businessId) {
            return;
        }
        try {
            AiUsageLog::create([
                'provider' => $t->provider,
                'model' => mb_substr((string) ($this->usage['model'] ?? $t->model), 0, 191) ?: null,
                'feature' => $this->feature ?? 'other',
                'own_key' => $t->ownKey,
                'input_tokens' => isset($this->usage['input_tokens']) ? (int) $this->usage['input_tokens'] : null,
                'output_tokens' => isset($this->usage['output_tokens']) ? (int) $this->usage['output_tokens'] : null,
                'status' => $error === null ? 'ok' : 'error',
                'error' => $error === null ? null : mb_substr($error, 0, 500),
                'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            ]);
        } catch (\Throwable $e) {
            Log::warning('[AI] usage not recorded', ['error' => $e->getMessage()]);
        }
    }

    /** Shows the error on the key in Settings and tells the owner (at most every 6 hours per provider). */
    private function flagKey(AiTarget $t, string $message): void
    {
        try {
            if ($t->keyId) {
                AiProviderKey::withoutGlobalScopes()->whereKey($t->keyId)
                    ->update(['last_error' => mb_substr($message, 0, 500), 'last_error_at' => now()]);
            }
            $businessId = Tenant::id();
            $owner = $businessId ? Business::query()->find($businessId)?->owner_user_id : null;
            if ($owner && Cache::add('ai-key-error:'.$businessId.':'.$t->provider, true, now()->addHours(6))) {
                app(NotificationService::class)->notify($businessId, [$owner], 'system', $t->label().' key needs attention',
                    $message, ['link' => '/settings/ai-providers']);
            }
        } catch (\Throwable $e) {
            Log::warning('[AI] could not flag the provider key', ['error' => $e->getMessage()]);
        }
    }

    /** Anthropic content may be a string or a list of blocks; OpenAI gets the joined text. */
    private static function flattenContent(string|array $content): string
    {
        if (is_string($content)) {
            return $content;
        }

        return collect($content)
            ->map(fn ($block) => is_string($block) ? $block : ($block['text'] ?? ''))
            ->filter()
            ->implode("\n");
    }
}
