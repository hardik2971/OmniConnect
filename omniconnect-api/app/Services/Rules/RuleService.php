<?php

namespace App\Services\Rules;

use App\Models\AutomationRule;
use App\Support\Tenant;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Rule CRUD (reference: rule.service). Runs in the current tenant context. */
class RuleService
{
    public function __construct(private readonly BuiltInRules $builtIns) {}

    public function paginate(array $filters, int $perPage = 20): LengthAwarePaginator
    {
        $query = AutomationRule::query();
        if (($search = trim((string) ($filters['search'] ?? ''))) !== '') {
            $query->where('name', 'like', "%{$search}%");
        }
        foreach (['trigger_type', 'action_type'] as $col) {
            if (! empty($filters[$col])) {
                $query->where($col, $filters[$col]);
            }
        }
        if (isset($filters['is_active']) && $filters['is_active'] !== '') {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }
        $sort = in_array($filters['sort'] ?? null, ['created_at', 'updated_at', 'name', 'execution_count', 'last_executed_at'], true) ? $filters['sort'] : 'created_at';
        $order = strtolower((string) ($filters['order'] ?? '')) === 'asc' ? 'asc' : 'desc';

        return $query->orderBy($sort, $order)->paginate($perPage);
    }

    /** Lazily provision the built-in rules for a business that predates them. */
    public function ensureBuiltIns(?string $userId): void
    {
        $businessId = Tenant::idOrFail();
        if (! $this->builtIns->hasAll($businessId)) {
            $this->builtIns->ensure($businessId, $userId);
        }
    }

    public function find(string $id): ?AutomationRule
    {
        return AutomationRule::query()->find($id);
    }

    public function create(array $data, ?string $userId): AutomationRule
    {
        $data['name'] = self::normalizeName($data['name']);
        $this->assertNameFree($data['name']);
        $this->validateAttributeTrigger($data['trigger_type'], $data['attribute_key_id'] ?? null);

        $rule = new AutomationRule;
        $rule->fill([
            'name' => $data['name'],
            'trigger_type' => $data['trigger_type'],
            'attribute_key_id' => $data['attribute_key_id'] ?? null,
            'filter_conditions' => $data['filter_conditions'] ?? null,
            'action_type' => $data['action_type'],
            'action_config' => $data['action_config'] ?? null,
            'is_active' => $data['is_active'] ?? false,
            'created_by' => $userId,
        ]);
        $rule->save();

        return $rule->fresh();
    }

    /** Copy every configurable field into a new non-built-in "Copy of …" rule. */
    public function duplicate(AutomationRule $source, ?string $userId): AutomationRule
    {
        $rule = new AutomationRule;
        $rule->fill([
            'name' => $this->copyName($source->name),
            'trigger_type' => $source->trigger_type,
            'attribute_key_id' => $source->attribute_key_id,
            'filter_conditions' => $source->filter_conditions,
            'action_type' => $source->action_type,
            'action_config' => $source->action_config,
            'is_active' => $source->is_active,
            'created_by' => $userId,
        ]);
        $rule->save();

        return $rule->fresh();
    }

    public function update(AutomationRule $rule, array $data): AutomationRule
    {
        if (array_key_exists('name', $data) && $data['name'] !== null) {
            $data['name'] = self::normalizeName($data['name']);
        }

        // Built-ins keep their identity: only the reply and the on/off state can change.
        if ($rule->built_in) {
            $allowed = array_intersect_key($data, array_flip(['action_config', 'is_active']));
            if (! $allowed) {
                throw new RuleException('Only the reply and active state of a built-in rule can be changed.', 400);
            }
            $rule->fill($allowed)->save();

            return $rule->fresh();
        }

        if (! empty($data['name']) && $data['name'] !== $rule->name) {
            $this->assertNameFree($data['name'], $rule->id);
        }
        $this->validateAttributeTrigger(
            $data['trigger_type'] ?? $rule->trigger_type,
            array_key_exists('attribute_key_id', $data) ? $data['attribute_key_id'] : $rule->attribute_key_id,
        );

        unset($data['built_in']);
        $rule->fill(array_intersect_key($data, array_flip([
            'name', 'trigger_type', 'attribute_key_id', 'filter_conditions', 'action_type', 'action_config', 'is_active',
        ])))->save();

        return $rule->fresh();
    }

    public function toggle(AutomationRule $rule, bool $isActive): AutomationRule
    {
        $rule->forceFill(['is_active' => $isActive])->save();

        return $rule->fresh();
    }

    public function delete(AutomationRule $rule): void
    {
        if ($rule->built_in) {
            throw new RuleException('Built-in rules cannot be deleted. Turn the rule off instead.', 400);
        }
        $rule->delete();
    }

    private function assertNameFree(string $name, ?string $exceptId = null): void
    {
        $exists = AutomationRule::query()
            ->where('name', $name)
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->exists();
        if ($exists) {
            throw new RuleException('A rule with this name already exists in your business account', 409, 'DUPLICATE_RULE_NAME');
        }
    }

    private function validateAttributeTrigger(string $triggerType, ?string $attributeKeyId): void
    {
        if (! in_array($triggerType, AutomationRule::ATTRIBUTE_TRIGGER_TYPES, true)) {
            return;
        }
        if (! $attributeKeyId) {
            throw new RuleException('attribute_key_id is required for attribute-based triggers', 422);
        }
        if (Schema::hasTable('attribute_keys')
            && ! DB::table('attribute_keys')->where('id', $attributeKeyId)->where('business_id', Tenant::id())->exists()) {
            throw new RuleException('Invalid attribute_key_id for this business account', 422);
        }
    }

    /** "Rule" → "Copy of Rule", then "Copy of Rule 1", … (copies of copies stay in one series). */
    private function copyName(string $sourceName, int $maxLength = 255): string
    {
        $prefix = 'Copy of ';
        $root = trim($sourceName);
        if (str_starts_with($root, $prefix)) {
            $rest = trim(preg_replace('/ \d+$/', '', substr($root, strlen($prefix))));
            $root = $rest !== '' ? $rest : $root;
        }
        for ($i = 0; $i < 100000; $i++) {
            $suffix = $i === 0 ? '' : " {$i}";
            $candidate = $prefix.$root.$suffix;
            if (mb_strlen($candidate) > $maxLength) {
                $candidate = $prefix.mb_substr($root, 0, max(0, $maxLength - strlen($prefix) - strlen($suffix))).$suffix;
            }
            if (! AutomationRule::query()->where('name', $candidate)->exists()) {
                return $candidate;
            }
        }

        return $prefix.$root.' '.uniqid();
    }

    private static function normalizeName(string $name): string
    {
        return trim(preg_replace('/\s+/u', ' ', $name));
    }
}
