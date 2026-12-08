<?php

namespace App\Services\AI;

/** Helpers shared by the JSON-emitting AI features (copywriter, flow generator). */
final class AiJson
{
    /** Strip code fences / prose and parse the first JSON object the model emits ([] on failure). */
    public static function parseObject(string $raw): array
    {
        $text = trim($raw);
        if (preg_match('/```(?:json)?\s*([\s\S]*?)```/i', $text, $m)) {
            $text = trim($m[1]);
        }
        if (! str_starts_with($text, '{') && preg_match('/\{[\s\S]*\}/', $text, $m)) {
            $text = $m[0];
        }
        $decoded = json_decode($text, true);

        return is_array($decoded) ? $decoded : [];
    }
}
