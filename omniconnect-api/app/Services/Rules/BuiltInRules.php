<?php

namespace App\Services\Rules;

use App\Models\AutomationRule;
use App\Support\Tenant;

/**
 * Built-in automation rules (Welcome Message / Out of Office). Provisioned per business,
 * INACTIVE, idempotently: an existing row (and its edited reply) is never touched.
 */
class BuiltInRules
{
    /** Evaluated after user rules. Cosmetic — `no-keyword-match` already defers them. */
    public const PRIORITY = 900;

    /** @return array<int, array{name: string, filter: array, text: string}> */
    public static function definitions(): array
    {
        return [
            [
                'name' => 'Welcome Message',
                'filter' => self::filter('builtin-welcome', 'Built-in welcome rule', RuleFilter::OP_IS_WITHIN),
                'text' => 'Hi! Thanks for reaching out. An agent will be with you shortly.',
            ],
            [
                'name' => 'Out of Office',
                'filter' => self::filter('builtin-ooo', 'Built-in out-of-office rule', RuleFilter::OP_IS_NOT_WITHIN),
                'text' => "Thanks for your message! We're currently outside our working hours — we'll get back to you as soon as we're online again.",
            ],
        ];
    }

    /** A condition the rule builder renders read-only. */
    public static function lockedCondition(string $id, string $type, array $value = []): array
    {
        return ['id' => $id, 'type' => $type, 'value' => (object) $value, 'locked' => true];
    }

    /** Contact opens a chat, inside (or outside) working hours, and no keyword rule replied. */
    public static function filter(string $groupId, string $description, string $hoursOperator): array
    {
        return [
            'groups' => [[
                'id' => $groupId,
                'conditions' => [
                    self::lockedCondition('builtin-initiates', RuleFilter::CONDITION_CONTACT_INITIATES_CHAT),
                    self::lockedCondition('builtin-hours', RuleFilter::CONDITION_TIMESTAMP, [
                        'operator' => $hoursOperator,
                        'timePeriod' => RuleFilter::PERIOD_WORKING_HOURS,
                    ]),
                    self::lockedCondition('builtin-no-keyword', RuleFilter::CONDITION_NO_KEYWORD_MATCH),
                ],
            ]],
            'totalConditions' => 3,
            'description' => $description,
            'priority' => self::PRIORITY,
        ];
    }

    /** Ensure the business has every built-in rule. Returns how many were created. */
    public function ensure(string $businessId, ?string $createdBy = null): int
    {
        return Tenant::run($businessId, function () use ($businessId, $createdBy) {
            $created = 0;
            foreach (self::definitions() as $def) {
                $rule = AutomationRule::withoutGlobalScope('business')->firstOrNew([
                    'business_id' => $businessId,
                    'built_in' => true,
                    'name' => $def['name'],
                ]);
                if ($rule->exists) {
                    continue;
                }
                // A user rule may already hold the name (unique per business) — never clobber it.
                if (AutomationRule::withoutGlobalScope('business')->where('business_id', $businessId)->where('name', $def['name'])->exists()) {
                    continue;
                }
                $rule->forceFill([
                    'business_id' => $businessId,
                    'created_by' => $createdBy,
                    'trigger_type' => AutomationRule::TRIGGER_NEW_MESSAGE,
                    'action_type' => AutomationRule::ACTION_SEND_MESSAGE,
                    'action_config' => ['text' => $def['text'], 'messageType' => 'text'],
                    'filter_conditions' => $def['filter'],
                    'is_active' => false,
                    'built_in' => true,
                ])->save();
                $created++;
            }

            return $created;
        });
    }

    public function hasAll(string $businessId): bool
    {
        return AutomationRule::withoutGlobalScope('business')
            ->where('business_id', $businessId)
            ->where('built_in', true)
            ->count() >= count(self::definitions());
    }
}
