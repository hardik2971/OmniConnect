<?php

namespace App\Services\Rules;

use App\Models\Business;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Evaluates a rule's filter_conditions against an inbound message context.
 * Supports the rule-builder `groups` format (OR of groups, AND within a group) and the
 * legacy flat format (match/keyword). No filter configured → matches every message.
 */
class RuleFilter
{
    public const CONDITION_INCOMING_MESSAGE = 'incoming-message';

    public const CONDITION_NO_KEYWORD_MATCH = 'no-keyword-match';

    public const CONDITION_MESSAGE_TYPE = 'message-type';

    public const CONDITION_CONTACT_INITIATES_CHAT = 'contact-initiates-chat';

    public const CONDITION_TIMESTAMP = 'timestamp';

    public const CONDITION_CONTACT = 'contact';

    public const CONDITION_CONTACT_ATTRIBUTE = 'contact-attribute';

    public const OP_IS_WITHIN = 'is-within';

    public const OP_IS_NOT_WITHIN = 'is-not-within';

    public const OP_IS_AFTER = 'is-after';

    public const OP_IS_BEFORE = 'is-before';

    public const PERIOD_WORKING_HOURS = 'working-hours';

    public const PERIOD_SPECIFIC_TIME = 'specific-time';

    public const DEFAULT_TIMEZONE = 'Asia/Kolkata';

    private const DAY_KEYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

    /** Per-run memo of the working-hours config, keyed by business id. */
    private array $hoursCache = [];

    /**
     * @param  array{keywordRuleMatched?: bool}|null  $ctx  per-run state shared across the rules of one inbound message
     */
    public function matches(mixed $filterConditions, string $messageBody, ?Conversation $conversation, ?Contact $contact, ?string $messageType = null, ?array $ctx = null): bool
    {
        $fc = is_array($filterConditions) ? $filterConditions : [];

        if (! empty($fc['groups']) && is_array($fc['groups'])) {
            return $this->matchesGroups($fc['groups'], $messageBody, $conversation, $contact, $messageType, $ctx);
        }

        if (! empty($fc['match']) || ! empty($fc['keyword'])) {
            return $this->matchesLegacy($fc, $messageBody, $conversation);
        }

        return true;
    }

    /** Tolerant match for non-message triggers: no filter at all → always matches. */
    public function matchesNonMessageTrigger(mixed $filterConditions, ?Conversation $conversation, ?Contact $contact): bool
    {
        $fc = is_array($filterConditions) ? $filterConditions : [];
        $hasGroups = ! empty($fc['groups']) && is_array($fc['groups']);
        $hasLegacy = ! empty($fc['match']) || ! empty($fc['keyword']);
        if (! $hasGroups && ! $hasLegacy) {
            return true;
        }

        return $this->matches($fc, '', $conversation, $contact);
    }

    /** True when the filter contains a condition of the given type in any group. */
    public static function hasConditionType(mixed $filterConditions, string $type): bool
    {
        $groups = is_array($filterConditions) ? ($filterConditions['groups'] ?? null) : null;
        if (! is_array($groups)) {
            return false;
        }
        foreach ($groups as $group) {
            foreach (($group['conditions'] ?? []) as $condition) {
                if (strtolower((string) ($condition['type'] ?? '')) === $type) {
                    return true;
                }
            }
        }

        return false;
    }

    /** True when the rule matches on what the customer typed (a keyword rule). */
    public static function keysOnMessageText(mixed $filterConditions): bool
    {
        $fc = is_array($filterConditions) ? $filterConditions : [];
        if (! empty($fc['groups']) && is_array($fc['groups'])) {
            return self::hasConditionType($fc, self::CONDITION_INCOMING_MESSAGE);
        }
        $match = strtolower((string) ($fc['match'] ?? ''));

        return $match === 'keyword' || ($match === '' && ! empty($fc['keyword']));
    }

    private function matchesGroups(array $groups, string $body, ?Conversation $conversation, ?Contact $contact, ?string $type, ?array $ctx): bool
    {
        foreach ($groups as $group) {
            $conditions = is_array($group['conditions'] ?? null) ? $group['conditions'] : [];
            if (! $conditions) {
                continue;
            }
            $all = true;
            foreach ($conditions as $condition) {
                if (! $this->matchesCondition(is_array($condition) ? $condition : [], $body, $conversation, $contact, $type, $ctx)) {
                    $all = false;
                    break;
                }
            }
            if ($all) {
                return true;
            }
        }

        return false;
    }

    private function matchesCondition(array $condition, string $body, ?Conversation $conversation, ?Contact $contact, ?string $type, ?array $ctx): bool
    {
        $value = is_array($condition['value'] ?? null) ? $condition['value'] : [];

        switch (strtolower((string) ($condition['type'] ?? ''))) {
            case self::CONDITION_INCOMING_MESSAGE:
                return $this->matchesKeywords($body, $value, $type);

            case self::CONDITION_NO_KEYWORD_MATCH:
                return empty($ctx['keywordRuleMatched']);

            case self::CONDITION_MESSAGE_TYPE:
                $allowed = array_values(array_filter((array) ($value['types'] ?? []), 'is_string'));
                if (! $allowed) {
                    return true;
                }
                $incoming = strtolower($type ?: 'text');
                foreach ($allowed as $t) {
                    if (strtolower($t) === $incoming) {
                        return true;
                    }
                }

                return false;

            case self::CONDITION_CONTACT_INITIATES_CHAT:
                return $conversation !== null && $this->isFirstInboundMessage($conversation);

            case self::CONDITION_TIMESTAMP:
                return $this->matchesTimestamp($value, $conversation);

            case self::CONDITION_CONTACT:
                return strtolower((string) ($value['operator'] ?? 'exists')) !== 'does-not-exist';

            case self::CONDITION_CONTACT_ATTRIBUTE:
                $key = trim((string) ($value['attribute'] ?? ''));
                if ($key === '') {
                    return false;
                }
                $attrs = $contact?->getAttribute('attributes');
                $raw = is_array($attrs) && array_key_exists($key, $attrs) ? $attrs[$key] : null;
                $attrValue = is_scalar($raw) ? (string) $raw : ($raw === null ? '' : json_encode($raw));
                $expected = (string) ($value['value'] ?? '');

                return match (trim((string) ($value['operator'] ?? '='))) {
                    'exists' => trim($attrValue) !== '',
                    'does-not-exist' => trim($attrValue) === '',
                    '!=' => $attrValue !== $expected,
                    'contains' => str_contains(self::norm($attrValue), self::norm($expected)),
                    'does-not-contain' => ! str_contains(self::norm($attrValue), self::norm($expected)),
                    default => $attrValue === $expected,
                };

            default:
                return false;
        }
    }

    private function matchesLegacy(array $fc, string $body, ?Conversation $conversation): bool
    {
        return match (strtolower((string) ($fc['match'] ?? ''))) {
            'keyword' => $this->matchesLegacyKeyword($body, $fc),
            'first_message' => $conversation !== null && $this->isFirstInboundMessage($conversation),
            'no_agent_reply' => $conversation !== null && $this->hasNoAgentReply($conversation),
            'outside_hours' => $conversation !== null && $this->isOutsideBusinessHours($conversation),
            'any' => true,
            default => ! empty($fc['keyword']) && $this->matchesLegacyKeyword($body, $fc),
        };
    }

    private function matchesLegacyKeyword(string $body, array $fc): bool
    {
        $keyword = trim((string) ($fc['keyword'] ?? ''));
        if ($keyword === '') {
            return false;
        }
        $cs = ! empty($fc['case_sensitive']);
        $msg = $cs ? trim($body) : self::norm($body);
        $kw = $cs ? $keyword : self::norm($keyword);

        return match ($fc['match_type'] ?? 'contains') {
            'exact' => $msg === $kw,
            'starts_with' => str_starts_with($msg, $kw),
            default => str_contains($msg, $kw),
        };
    }

    public function matchesKeywords(string $body, array $value, ?string $messageType): bool
    {
        $keywords = array_values(array_filter((array) ($value['keywords'] ?? []), fn ($k) => is_string($k) && trim($k) !== ''));
        if (! $keywords) {
            return false;
        }
        $method = strtolower((string) ($value['matchingMethod'] ?? 'fuzzy'));
        $threshold = (float) ($value['matchingThreshold'] ?? 80);
        $msg = self::norm($body);
        $inboundType = self::normalizeInboundType($messageType);
        if ($msg === '' && $inboundType === '') {
            return false;
        }

        foreach ($keywords as $raw) {
            $keyword = self::norm($raw);
            if ($keyword === '') {
                continue;
            }
            // A keyword naming the inbound type ("image", "sticker", …) matches that type.
            if ($inboundType === $keyword) {
                return true;
            }
            if ($msg === '') {
                continue;
            }
            if ($method === 'exact' && $msg === $keyword) {
                return true;
            }
            if ($method === 'contains' && str_contains($msg, $keyword)) {
                return true;
            }
            if ($method === 'fuzzy') {
                if ($msg === $keyword || str_contains($msg, $keyword)) {
                    return true;
                }
                if (self::bestWindowSimilarity($msg, $keyword) * 100 >= $threshold) {
                    return true;
                }
            }
        }

        return false;
    }

    public function isFirstInboundMessage(Conversation $conversation): bool
    {
        return Message::withoutGlobalScope('business')
            ->where('conversation_id', $conversation->id)
            ->where('direction', 'inbound')
            ->count() <= 1;
    }

    private function hasNoAgentReply(Conversation $conversation): bool
    {
        return ! Message::withoutGlobalScope('business')
            ->where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->where('sender_type', 'user')
            ->exists();
    }

    /**
     * The business's working-hours config ({ timezone, holiday_mode, days }) from the core
     * `business_hours` table, or null when none is configured (→ always "within hours").
     */
    public function workingHoursConfig(string $businessId): ?array
    {
        if (array_key_exists($businessId, $this->hoursCache)) {
            return $this->hoursCache[$businessId];
        }
        $config = null;
        if (Schema::hasTable('business_hours')) {
            $raw = DB::table('business_hours')->where('business_id', $businessId)->value('working_hours_config');
            $decoded = is_string($raw) ? json_decode($raw, true) : $raw;
            $config = is_array($decoded) ? $decoded : null;
        }

        return $this->hoursCache[$businessId] = $config;
    }

    public function isOutsideBusinessHours(Conversation $conversation, ?\DateTimeInterface $at = null): bool
    {
        return ! self::isWithinWorkingHours($this->workingHoursConfig($conversation->business_id), $at ?? now());
    }

    /** True when $at falls inside the configured working hours (holiday mode = closed). */
    public static function isWithinWorkingHours(?array $config, \DateTimeInterface $at): bool
    {
        if (! $config) {
            return true;
        }
        if (! empty($config['holiday_mode'])) {
            return false;
        }
        $zone = trim((string) ($config['timezone'] ?? '')) ?: self::DEFAULT_TIMEZONE;
        try {
            $local = CarbonImmutable::instance($at)->setTimezone($zone);
        } catch (\Throwable) {
            return true;
        }
        $day = $config['days'][self::DAY_KEYS[(int) $local->isoWeekday()]] ?? null;
        if (! is_array($day) || empty($day['open'])) {
            return false;
        }
        $minutes = $local->hour * 60 + $local->minute;
        foreach (($day['ranges'] ?? []) as $range) {
            $from = self::minutesOfDay($range['from'] ?? '') ?? 0;
            $to = self::minutesOfDay($range['to'] ?? '') ?? 0;
            $within = $to <= $from ? ($minutes >= $from || $minutes < $to) : ($minutes >= $from && $minutes < $to);
            if ($within) {
                return true;
            }
        }

        return false;
    }

    private function matchesTimestamp(array $value, ?Conversation $conversation): bool
    {
        $operator = strtolower((string) ($value['operator'] ?? self::OP_IS_WITHIN));
        $period = str_replace('_', '-', strtolower((string) ($value['timePeriod'] ?? self::PERIOD_WORKING_HOURS)));

        if ($period === self::PERIOD_SPECIFIC_TIME) {
            $zone = self::DEFAULT_TIMEZONE;
            if ($conversation) {
                $config = $this->workingHoursConfig($conversation->business_id);
                $zone = trim((string) ($config['timezone'] ?? ''))
                    ?: (Business::query()->whereKey($conversation->business_id)->value('timezone') ?: self::DEFAULT_TIMEZONE);
            }
            try {
                $local = now()->setTimezone($zone);
            } catch (\Throwable) {
                $local = now();
            }
            $now = $local->hour * 60 + $local->minute;

            if ($operator === self::OP_IS_AFTER || $operator === self::OP_IS_BEFORE) {
                $mark = self::minutesOfDay($value['time'] ?? null);
                if ($mark === null) {
                    return false;
                }

                return $operator === self::OP_IS_AFTER ? $now >= $mark : $now < $mark;
            }
            $from = self::minutesOfDay($value['from'] ?? null);
            $to = self::minutesOfDay($value['to'] ?? null);
            if ($from === null || $to === null) {
                return false;
            }
            $within = $to <= $from ? ($now >= $from || $now < $to) : ($now >= $from && $now < $to);

            return $operator === self::OP_IS_NOT_WITHIN ? ! $within : $within;
        }

        if ($period === self::PERIOD_WORKING_HOURS || $period === 'business-hours') {
            $outside = $conversation !== null && $this->isOutsideBusinessHours($conversation);

            return ($operator === self::OP_IS_NOT_WITHIN || $operator === 'is-outside') ? $outside : ! $outside;
        }

        // Retired periods (last-24h/7d/30d) always matched in the reference — keep them inert.
        return true;
    }

    private static function minutesOfDay(mixed $value): ?int
    {
        if (! preg_match('/^(\d{1,2}):(\d{2})$/', trim((string) $value), $m)) {
            return null;
        }
        $h = (int) $m[1];
        $min = (int) $m[2];
        if ($h > 23 || $min > 59) {
            return null;
        }

        return $h * 60 + $min;
    }

    private static function norm(string $value): string
    {
        return mb_strtolower(trim($value));
    }

    private static function normalizeInboundType(?string $type): string
    {
        $t = self::norm((string) $type);

        return match ($t) {
            'document', 'doc' => 'document',
            'audio', 'voice' => 'audio',
            'interactive', 'button' => 'interactive',
            default => $t,
        };
    }

    /** Unicode-safe Levenshtein distance. */
    private static function levenshtein(string $a, string $b): int
    {
        $a = mb_str_split($a);
        $b = mb_str_split($b);
        $prev = range(0, count($a));
        foreach ($b as $i => $bc) {
            $cur = [$i + 1];
            foreach ($a as $j => $ac) {
                $cur[$j + 1] = min($prev[$j + 1] + 1, $cur[$j] + 1, $prev[$j] + ($ac === $bc ? 0 : 1));
            }
            $prev = $cur;
        }

        return $prev[count($a)];
    }

    private static function similarity(string $a, string $b): float
    {
        $a = self::norm($a);
        $b = self::norm($b);
        if ($a === '' && $b === '') {
            return 1.0;
        }
        if ($a === '' || $b === '') {
            return 0.0;
        }
        $max = max(mb_strlen($a), mb_strlen($b));

        return ($max - self::levenshtein($a, $b)) / $max;
    }

    /** Best similarity between $keyword and any run of words in $msg of the keyword's length. */
    private static function bestWindowSimilarity(string $msg, string $keyword): float
    {
        $words = preg_split('/\s+/u', $msg, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $span = count(preg_split('/\s+/u', $keyword, -1, PREG_SPLIT_NO_EMPTY) ?: []);
        if (! $words || ! $span) {
            return 0.0;
        }
        if (count($words) < $span) {
            return self::similarity($msg, $keyword);
        }
        $best = 0.0;
        for ($i = 0; $i + $span <= count($words); $i++) {
            $best = max($best, self::similarity(implode(' ', array_slice($words, $i, $span)), $keyword));
            if ($best >= 1.0) {
                break;
            }
        }

        return $best;
    }
}
