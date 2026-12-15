<?php

namespace App\Services\AI;

use App\Exceptions\ServiceUnavailableException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The single LLM client shared by the inbox (conversation summaries) and the AI/automation modules.
 *
 * Provider is chosen by AI_PROVIDER (anthropic | openai). When unset, it uses Anthropic if
 * ANTHROPIC_API_KEY is present, otherwise OpenAI if OPENAI_API_KEY is present.
 * Callers always pass Anthropic-style input (a system prompt + user/assistant messages) and get plain text back.
 */
class ClaudeClient
{
    public const ENDPOINT = 'https://api.anthropic.com/v1/messages';

    public const OPENAI_ENDPOINT = 'https://api.openai.com/v1/chat/completions';

    /** Figures of the last call, as far as the provider reports them. @var array{model?: ?string, input_tokens?: ?int, output_tokens?: ?int} */
    public array $usage = [];

    /** Seconds to wait for an answer. */
    public int $timeout = 90;

    /** OpenAI-compatible chat endpoint: OpenAI by default, or OPENAI_BASE_URL (Gemini, Groq, OpenRouter, Ollama…). */
    public static function openAiEndpoint(): string
    {
        $base = rtrim((string) config('services.openai.base_url'), '/');

        return $base === '' ? self::OPENAI_ENDPOINT : $base.'/chat/completions';
    }

    public function provider(): string
    {
        $configured = strtolower((string) config('services.ai.provider'));
        if (in_array($configured, ['anthropic', 'openai'], true)) {
            return $configured;
        }

        return config('services.anthropic.key') || ! config('services.openai.key') ? 'anthropic' : 'openai';
    }

    public function isConfigured(): bool
    {
        return (bool) config('services.'.$this->provider().'.key');
    }

    /**
     * @param  array<int, array{role: 'user'|'assistant', content: string|array}>  $messages
     * @return string The text of the reply.
     *
     * @throws ServiceUnavailableException when no API key is configured or the API fails.
     */
    public function complete(string $system, array $messages, int $maxTokens = 1024, ?float $temperature = null): string
    {
        $this->usage = [];

        return $this->provider() === 'openai'
            ? $this->completeWithOpenAi($system, $messages, $maxTokens, $temperature)
            : $this->completeWithAnthropic($system, $messages, $maxTokens, $temperature);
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

    private function completeWithAnthropic(string $system, array $messages, int $maxTokens, ?float $temperature): string
    {
        $key = config('services.anthropic.key');
        if (! $key) {
            throw new ServiceUnavailableException('AI features are not configured on this server (missing ANTHROPIC_API_KEY).');
        }

        try {
            $response = self::post(Http::withHeaders([
                'x-api-key' => $key,
                'anthropic-version' => '2023-06-01',
            ])->acceptJson()->timeout($this->timeout), self::ENDPOINT, array_filter([
                'model' => config('services.anthropic.model'),
                'max_tokens' => $maxTokens,
                'system' => $system !== '' ? $system : null,
                'messages' => $messages,
                'temperature' => $temperature,
            ], fn ($v) => $v !== null));
        } catch (ConnectionException) {
            throw new ServiceUnavailableException('Could not reach the AI service. Please try again.', 502);
        }

        $this->throwIfFailed($response);
        $this->usage = ['model' => $response->json('model'), 'input_tokens' => $response->json('usage.input_tokens'), 'output_tokens' => $response->json('usage.output_tokens')];

        return trim(collect($response->json('content', []))
            ->where('type', 'text')
            ->pluck('text')
            ->implode("\n"));
    }

    private function completeWithOpenAi(string $system, array $messages, int $maxTokens, ?float $temperature): string
    {
        $key = config('services.openai.key');
        $endpoint = self::openAiEndpoint();
        // OpenAI itself requires max_completion_tokens; compatible providers expect max_tokens.
        $limitField = str_starts_with($endpoint, 'https://api.openai.com/') ? 'max_completion_tokens' : 'max_tokens';
        if (! $key) {
            throw new ServiceUnavailableException('AI features are not configured on this server (missing OPENAI_API_KEY).');
        }

        $chat = $system !== '' ? [['role' => 'system', 'content' => $system]] : [];
        foreach ($messages as $message) {
            $chat[] = ['role' => $message['role'], 'content' => self::flattenContent($message['content'])];
        }

        try {
            $response = self::post(Http::withToken($key)->acceptJson()->timeout($this->timeout), $endpoint, [
                'model' => config('services.openai.model'),
                $limitField => $maxTokens,
                'messages' => $chat,
            ] + ($temperature === null ? [] : ['temperature' => $temperature]));
        } catch (ConnectionException) {
            throw new ServiceUnavailableException('Could not reach the AI service. Please try again.', 502);
        }

        $this->throwIfFailed($response);
        $this->usage = ['model' => $response->json('model'), 'input_tokens' => $response->json('usage.prompt_tokens'), 'output_tokens' => $response->json('usage.completion_tokens')];

        return trim((string) $response->json('choices.0.message.content', ''));
    }

    private function throwIfFailed($response): void
    {
        if ($response->failed()) {
            // OpenAI/Anthropic: {error:{message}}; Gemini's OpenAI endpoint: [{error:{message}}].
            $detail = $response->json('error.message') ?? $response->json('0.error.message') ?? 'HTTP '.$response->status();
            throw new ServiceUnavailableException('The AI service rejected the request: '.$detail, $response->status() === 429 ? 429 : 502);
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
