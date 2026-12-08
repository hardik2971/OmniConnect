<?php

namespace App\Services\AI;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * AI image generation (reference: ai-image.service — NVIDIA-hosted FLUX.1-schnell). Anthropic
 * has no image generation, so this keeps the reference provider behind its own config:
 * services.nvidia.{api_key, image_api_base, image_model}. Unconfigured → callers return 501.
 */
class AiImageService
{
    public const DEFAULT_API_BASE = 'https://ai.api.nvidia.com/v1/genai';
    public const DEFAULT_MODEL = 'black-forest-labs/flux.1-schnell';
    public const STEPS = 4;
    public const CFG_SCALE = 0;
    public const WIDTH = 1024;
    public const HEIGHT = 1024;

    public static function isConfigured(): bool
    {
        return ! empty(config('services.nvidia.api_key'));
    }

    /**
     * @return array{image_base64: string, mime_type: string}
     *
     * @throws AiAgentException
     */
    public function generate(string $prompt): array
    {
        if (! self::isConfigured()) {
            throw new AiAgentException('AI image generation is not configured on the server.', 501);
        }
        $base = rtrim((string) (config('services.nvidia.image_api_base') ?: self::DEFAULT_API_BASE), '/');
        $model = (string) (config('services.nvidia.image_model') ?: self::DEFAULT_MODEL);

        $res = Http::timeout(90)->acceptJson()
            ->withToken((string) config('services.nvidia.api_key'))
            ->post("{$base}/{$model}", [
                'prompt' => trim($prompt),
                'mode' => 'base',
                'cfg_scale' => self::CFG_SCALE,
                'width' => self::WIDTH,
                'height' => self::HEIGHT,
                'seed' => random_int(0, 999999999),
                'steps' => self::STEPS,
            ]);

        $data = $res->json() ?? [];
        if (! $res->successful()) {
            $detail = $data['detail'] ?? null;
            $msg = is_array($detail)
                ? implode('; ', array_map(fn ($d) => is_array($d) ? ($d['msg'] ?? json_encode($d)) : (string) $d, $detail))
                : (is_string($detail) ? $detail : '');
            Log::warning('[AiImage] request failed', ['status' => $res->status()]);
            throw new AiAgentException($msg ?: ($data['error'] ?? $data['message'] ?? "Image generation failed (HTTP {$res->status()})."), 502);
        }

        $b64 = collect($data['artifacts'] ?? [])->first(fn ($a) => ! empty($a['base64']))['base64'] ?? null;
        $b64 ??= $data['image'] ?? (collect($data['data'] ?? [])->first(fn ($d) => ! empty($d['b64_json']))['b64_json'] ?? null);
        if (! is_string($b64) || $b64 === '') {
            throw new AiAgentException('The model did not return an image. Try rephrasing your prompt.', 502);
        }
        if (str_contains($b64, ',')) {
            $b64 = substr($b64, strpos($b64, ',') + 1);
        }

        return ['image_base64' => $b64, 'mime_type' => self::mimeFromBase64($b64)];
    }

    private static function mimeFromBase64(string $b64): string
    {
        return match (true) {
            str_starts_with($b64, '/9j/') => 'image/jpeg',
            str_starts_with($b64, 'UklGR') => 'image/webp',
            default => 'image/png',
        };
    }
}
