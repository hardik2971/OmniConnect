<?php

namespace App\Services\Phone;

use App\Models\BotFlow;
use App\Models\BotNode;
use App\Models\VoiceBot;
use App\Support\Phone;
use Illuminate\Support\Collection;

/**
 * What the live call, the dry run and the publish check must agree on about voice steps: their settings with
 * defaults, the branches they leave by, and what each one needs before the flow can answer calls.
 */
final class VoiceFlow
{
    public const DEFAULT_VOICE = 'Polly.Joanna-Neural';

    /** Keys a caller can press in a menu. */
    public const KEYS = ['1', '2', '3', '4', '5', '6', '7', '8', '9', '0', '*', '#'];

    /** Branch names (edge condition_value). The plain output has none. */
    public const NO_INPUT = 'timeout';

    public const INVALID = 'invalid';

    public const OPEN = 'open';

    public const CLOSED = 'closed';

    public const NO_ANSWER = 'no_answer';

    /** Steps that wait for Twilio to come back (a key press, speech, a recording, a transfer). */
    public const WAITING = ['voice_menu', 'voice_digits', 'voice_speech', 'voice_record', 'voice_transfer'];

    private const DEFAULTS = [
        'voice' => null, 'timeout' => 6, 'retries' => 2, 'options' => [], 'max_digits' => 4, 'finish_on_key' => '#',
        'number' => '', 'caller_id' => 'line', 'dial_timeout' => 25, 'voice_bot_id' => null, 'max_length' => 120, 'beep' => true,
        'invalid_text' => '', 'no_input_text' => '',
    ];

    /** Validation rules for `voice_settings` of posted steps (merged into the graph rules). */
    public static function rules(string $prefix = 'nodes.*.voice_settings'): array
    {
        return [
            $prefix => 'nullable|array',
            "$prefix.voice" => ['nullable', 'string', 'in:'.implode(',', array_keys(Voices::ALL))],
            "$prefix.timeout" => 'nullable|integer|min:1|max:30',
            "$prefix.retries" => 'nullable|integer|min:0|max:5',
            "$prefix.options" => 'nullable|array|max:12',
            "$prefix.options.*.key" => ['required', 'string', 'in:'.implode(',', self::KEYS)],
            "$prefix.options.*.label" => 'nullable|string|max:60',
            "$prefix.max_digits" => 'nullable|integer|min:1|max:20',
            "$prefix.finish_on_key" => 'nullable|string|in:#,*',
            "$prefix.number" => 'nullable|string|max:32',
            "$prefix.caller_id" => 'nullable|in:line,caller',
            "$prefix.dial_timeout" => 'nullable|integer|min:5|max:60',
            "$prefix.voice_bot_id" => 'nullable|uuid',
            "$prefix.max_length" => 'nullable|integer|min:5|max:600',
            "$prefix.beep" => 'nullable|boolean',
            "$prefix.invalid_text" => 'nullable|string|max:500',
            "$prefix.no_input_text" => 'nullable|string|max:500',
        ];
    }

    /** @return array<string, mixed> */
    public static function settings(BotNode $node): array
    {
        $s = array_intersect_key(is_array($node->voice_settings) ? $node->voice_settings : [], self::DEFAULTS);

        return array_merge(self::DEFAULTS, array_filter($s, fn ($v) => $v !== null && $v !== ''));
    }

    /** @return list<array{key: string, label: string}> menu options in order, one per key */
    public static function options(BotNode $node): array
    {
        $seen = [];
        foreach ((array) (self::settings($node)['options'] ?? []) as $o) {
            $key = is_array($o) ? (string) ($o['key'] ?? '') : '';
            if (in_array($key, self::KEYS, true) && ! isset($seen[$key])) {
                $seen[$key] = ['key' => $key, 'label' => mb_substr(trim((string) ($o['label'] ?? '')), 0, 60)];
            }
        }

        return array_values($seen);
    }

    public static function voiceOf(BotNode $node, ?BotFlow $flow): string
    {
        $voice = (string) (self::settings($node)['voice'] ?? '');
        if (isset(Voices::ALL[$voice])) {
            return $voice;
        }

        return isset(Voices::ALL[(string) $flow?->voice]) ? (string) $flow->voice : self::DEFAULT_VOICE;
    }

    /** A number to transfer to, as +digits, or null when it isn't a phone number. */
    public static function number(string $raw): ?string
    {
        $digits = Phone::digits($raw);

        return str_starts_with(trim($raw), '+') && strlen($digits) >= 8 && strlen($digits) <= 15 ? '+'.$digits : null;
    }

    public static function isVoiceStep(string $type): bool
    {
        return in_array($type, BotNode::VOICE_TYPES, true);
    }

    /** Whether a step can be used in a flow of this kind. */
    public static function fits(string $type, bool $voiceFlow): bool
    {
        return $voiceFlow
            ? self::isVoiceStep($type) || in_array($type, BotNode::VOICE_SHARED_TYPES, true)
            : ! self::isVoiceStep($type);
    }

    /**
     * What keeps the voice steps of a flow from answering calls.
     *
     * @param  Collection<int, BotNode>  $nodes
     * @param  Collection<int, array{source_node_id: string, condition_value: ?string}>  $edges
     * @return list<string>
     */
    public static function problems(Collection $nodes, Collection $edges): array
    {
        $problems = [];
        $wired = fn (BotNode $n, string $branch) => $edges->contains(fn ($e) => (string) $e['source_node_id'] === (string) $n->id && (string) ($e['condition_value'] ?? '') === $branch);
        foreach ($nodes as $n) {
            $label = trim((string) $n->label) ?: self::label($n->node_type);
            $s = self::settings($n);
            $text = trim((string) $n->content_text) !== '';
            $missing = match ($n->node_type) {
                'voice_say' => $text ? null : 'the words to say',
                'voice_play' => self::audio($n) ? null : 'an audio file',
                'voice_menu' => ! $text ? 'the words to say before the options' : (self::options($n) ? null : 'at least one option'),
                'voice_digits' => trim((string) $n->save_variable) === '' ? 'a variable to save the keys in' : null,
                'voice_speech' => ! $text ? 'the question' : (trim((string) $n->save_variable) === '' ? 'a variable to save the answer in' : null),
                'voice_bot' => $s['voice_bot_id'] && VoiceBot::whereKey($s['voice_bot_id'])->exists() ? null : 'a voice bot',
                'voice_transfer' => self::number((string) $s['number']) ? null : 'a phone number with its country code',
                default => null,
            };
            if ($missing) {
                $problems[] = "The \"{$label}\" step needs {$missing}.";
            }
            if ($n->node_type === 'voice_menu') {
                $open = array_values(array_filter(array_column(self::options($n), 'key'), fn ($k) => ! $wired($n, $k)));
                if ($open) {
                    $problems[] = 'Connect '.(count($open) === 1 ? 'option '.$open[0] : 'options '.implode(', ', $open))." of the \"{$label}\" step.";
                }
            }
            if ($n->node_type === 'voice_hours' && (! $wired($n, self::OPEN) || ! $wired($n, self::CLOSED))) {
                $problems[] = "Connect both the open and the closed paths of the \"{$label}\" step.";
            }
        }

        return $problems;
    }

    /** @return array{bot_media_id: string, sys_filename: string, filename?: string}|null */
    public static function audio(BotNode $node): ?array
    {
        $item = collect($node->media_items ?? [])->first(fn ($m) => is_array($m) && ($m['media_type'] ?? '') === 'audio' && ! empty($m['bot_media_id']));

        return $item ?: null;
    }

    public static function label(string $type): string
    {
        return [
            'voice_say' => 'Say', 'voice_play' => 'Play audio', 'voice_menu' => 'Keypad menu', 'voice_digits' => 'Collect digits',
            'voice_speech' => 'Speech question', 'voice_bot' => 'Connect to voice bot', 'voice_transfer' => 'Transfer to number',
            'voice_hours' => 'Business hours', 'voice_record' => 'Record voicemail', 'voice_hangup' => 'Hang up',
            'condition' => 'Condition', 'update_attribute' => 'Update attribute',
        ][$type] ?? ucfirst(str_replace(['_', '-'], ' ', $type));
    }
}
