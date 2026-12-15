<?php

namespace App\Services\Bot;

/** Decisions the live engine and the dry run must make the same way: condition rules and answer checks. */
class BotRules
{
    /**
     * Index of the first matching rule, or -1 (→ the default edge). A rule looks at a variable or, with
     * `source` = tag, at the tags of the contact and the chat.
     *
     * @param  string[]  $tags
     */
    public static function match(array $conditions, array $variables, array $attrs, array $tags): int
    {
        $tags = array_map(fn ($t) => mb_strtolower(trim((string) $t)), $tags);
        foreach (array_values($conditions) as $i => $cond) {
            $raw = $cond['value'] ?? '';
            $operator = $cond['operator'] ?? null;

            if (($cond['source'] ?? null) === 'tag') {
                $has = in_array(mb_strtolower(trim((string) (is_array($raw) ? ($raw[0] ?? '') : $raw))), $tags, true);
                if ($operator === 'has_not' ? ! $has : $has) {
                    return $i;
                }

                continue;
            }

            $key = WebhookRequestBuilder::normalizeVariableName((string) ($cond['variable'] ?? ''));
            $value = WebhookRequestBuilder::resolveCi($variables, $key) ?? WebhookRequestBuilder::resolveCi($attrs, $key) ?? '';
            if ($operator === 'contains') {
                $candidates = is_array($raw) ? $raw : [$raw];
                $match = collect($candidates)->contains(fn ($v) => is_string($v) && $v !== '' && str_contains(mb_strtolower($value), mb_strtolower($v)));
            } else {
                $compare = (string) ((is_array($raw) ? ($raw[0] ?? '') : $raw) ?? '');
                $match = match ($operator) {
                    'equals' => mb_strtolower($value) === mb_strtolower($compare),
                    'not_equals' => mb_strtolower($value) !== mb_strtolower($compare),
                    'greater_than' => is_numeric($value) && is_numeric($compare) && (float) $value > (float) $compare,
                    'less_than' => is_numeric($value) && is_numeric($compare) && (float) $value < (float) $compare,
                    default => false,
                };
            }
            if ($match) {
                return $i;
            }
        }

        return -1;
    }

    /** What to tell the customer when an answer isn't of the expected kind, or null when it is fine. */
    public static function answerProblem(string $inputType, string $answer): ?string
    {
        $answer = trim($answer);

        return match ($inputType) {
            'email' => preg_match('/^[^\s@]+@[^\s@]+\.[^\s@]+$/', $answer) ? null : 'Please enter a valid email address.',
            'phone' => preg_match('/^\d{7,15}$/', self::phoneDigits($answer)) ? null : 'Please enter a valid mobile number.',
            'number' => $answer !== '' && is_numeric($answer) ? null : 'Please enter a valid number.',
            default => null,
        };
    }

    public static function phoneDigits(string $answer): string
    {
        return (string) preg_replace('/[\s\-().+]/', '', trim($answer));
    }
}
