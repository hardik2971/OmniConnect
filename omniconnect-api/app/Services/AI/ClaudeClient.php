<?php

namespace App\Services\AI;

use App\Exceptions\ServiceUnavailableException;
use Illuminate\Http\Client\ConnectionException;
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
    public function complete(string $system, array $messages, int $maxTokens = 1024): string
    {
        return $this->provider() === 'openai'
            ? $this->completeWithOpenAi($system, $messages, $maxTokens)
            : $this->completeWithAnthropic($system, $messages, $maxTokens);
    }

    private function completeWithAnthropic(string $system, array $messages, int $maxTokens): string
    {
        $key = config('services.anthropic.key');
        if (! $key) {
            throw new ServiceUnavailableException('AI features are not configured on this server (missing ANTHROPIC_API_KEY).');
        }

        try {
            $response = Http::withHeaders([
                'x-api-key' => $key,
                'anthropic-version' => '2023-06-01',
            ])->acceptJson()->timeout(90)->post(self::ENDPOINT, array_filter([
                'model' => config('services.anthropic.model'),
                'max_tokens' => $maxTokens,
                'system' => $system !== '' ? $system : null,
                'messages' => $messages,
            ], fn ($v) => $v !== null));
        } catch (ConnectionException) {
            throw new ServiceUnavailableException('Could not reach the AI service. Please try again.', 502);
        }

        $this->throwIfFailed($response);

        return trim(collect($response->json('content', []))
            ->where('type', 'text')
            ->pluck('text')
            ->implode("\n"));
    }

    private function completeWithOpenAi(string $system, array $messages, int $maxTokens): string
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
            $response = Http::withToken($key)
                ->acceptJson()
                ->timeout(90)
                ->post($endpoint, [
                    'model' => config('services.openai.model'),
                    $limitField => $maxTokens,
                    'messages' => $chat,
                ]);
        } catch (ConnectionException) {
            throw new ServiceUnavailableException('Could not reach the AI service. Please try again.', 502);
        }

        $this->throwIfFailed($response);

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
