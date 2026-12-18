<?php

namespace App\Services\AI;

/**
 * The AI providers a workspace can bring its own key for, and the AI features that can be pointed at one.
 *
 * Two drivers: `anthropic` (Messages API) and `openai` (Chat Completions). Every other provider is called
 * through its official OpenAI-compatible endpoint (Gemini's /v1beta/openai, Groq's /openai/v1, …).
 * `models` is a short fallback list, used only when the provider's models endpoint can't be read.
 */
final class AiProviderCatalog
{
    public const PROVIDERS = [
        'openai' => [
            'label' => 'OpenAI',
            'driver' => 'openai',
            'base_url' => 'https://api.openai.com/v1',
            'models' => ['gpt-4o-mini', 'gpt-4o', 'gpt-4.1-mini', 'gpt-4.1', 'gpt-5-mini', 'gpt-5'],
        ],
        'anthropic' => [
            'label' => 'Anthropic Claude',
            'driver' => 'anthropic',
            'base_url' => 'https://api.anthropic.com/v1',
            'models' => ['claude-sonnet-4-5', 'claude-haiku-4-5', 'claude-opus-4-1'],
        ],
        'gemini' => [
            'label' => 'Google Gemini',
            'driver' => 'openai',
            'base_url' => 'https://generativelanguage.googleapis.com/v1beta/openai',
            'models' => ['gemini-2.5-flash', 'gemini-2.5-pro', 'gemini-2.0-flash'],
        ],
        'groq' => [
            'label' => 'Groq',
            'driver' => 'openai',
            'base_url' => 'https://api.groq.com/openai/v1',
            'models' => ['llama-3.3-70b-versatile', 'llama-3.1-8b-instant'],
        ],
        'deepseek' => [
            'label' => 'DeepSeek',
            'driver' => 'openai',
            'base_url' => 'https://api.deepseek.com',
            'models' => ['deepseek-chat', 'deepseek-reasoner'],
        ],
        'xai' => [
            'label' => 'xAI Grok',
            'driver' => 'openai',
            'base_url' => 'https://api.x.ai/v1',
            'models' => ['grok-4', 'grok-3-mini'],
        ],
        'mistral' => [
            'label' => 'Mistral AI',
            'driver' => 'openai',
            'base_url' => 'https://api.mistral.ai/v1',
            'models' => ['mistral-large-latest', 'mistral-small-latest', 'codestral-latest'],
        ],
        'openrouter' => [
            'label' => 'OpenRouter',
            'driver' => 'openai',
            'base_url' => 'https://openrouter.ai/api/v1',
            'models' => ['openai/gpt-4o-mini', 'anthropic/claude-sonnet-4.5', 'google/gemini-2.5-flash'],
        ],
    ];

    /** Feature key → label. ClaudeClient::for() tags each call with one of these. */
    public const FEATURES = [
        'inbox' => 'Inbox suggestions and summaries',
        'ai_agent' => 'AI agents and chatbots',
        'voice_bot' => 'Voice bots',
        'copilot' => 'Copilot',
        'flows' => 'Flow builder',
        'copywriter' => 'Campaign copy and checks',
        'comment_dm' => 'Comment to DM',
    ];

    /** Model ids in a provider's list that can't chat (embeddings, speech, images…). */
    private const NON_CHAT = '/(embed|tts|whisper|transcribe|dall-e|davinci|babbage|moderation|audio|realtime|image|search|guard|rerank|ocr)/i';

    public static function exists(string $provider): bool
    {
        return isset(self::PROVIDERS[$provider]);
    }

    public static function get(string $provider): array
    {
        return self::PROVIDERS[$provider];
    }

    public static function label(string $provider): string
    {
        return self::PROVIDERS[$provider]['label'] ?? ucfirst($provider);
    }

    /** Chat model ids from a provider's /models answer, sorted by id. */
    public static function chatModels(array $ids): array
    {
        return collect($ids)
            ->map(fn ($id) => preg_replace('#^models/#', '', (string) $id)) // Gemini lists "models/gemini-…"
            ->filter(fn ($id) => $id !== '' && ! preg_match(self::NON_CHAT, $id))
            ->unique()
            ->sort()
            ->values()
            ->all();
    }
}
