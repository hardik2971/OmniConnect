<?php

namespace App\Services\Contacts;

use App\Models\Contact;
use App\Models\Segment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Segment filter engine. A dynamic segment = filters [{field, operator, value, key?}] combined with
 * match all|any, plus pinned members (segment_contacts.excluded=false) minus exclusions (excluded=true).
 * A static segment = its member rows only.
 *
 * Fields: name, phone|contact_no|wa_id, email, source, country_code, allow_campaign, is_blocked, tag|tags,
 * created_at, last_message_at, attribute (with key) or "attribute.<key>" / "attributes.<key>".
 * Operators: equals, not_equals, contains, not_contains, starts_with, ends_with, is_empty, is_not_empty,
 * in, not_in, before, after, between, greater_than, less_than, has_any, has_all, has_none.
 * Builder aliases (stored as sent): has → has_any, not_has → has_none, is_set → is_not_empty, is_not_set → is_empty.
 * Attribute fields may also be written "attribute:<key>".
 */
class SegmentService
{
    public const OPERATORS = ['equals', 'not_equals', 'contains', 'not_contains', 'starts_with', 'ends_with', 'is_empty', 'is_not_empty',
        'in', 'not_in', 'before', 'after', 'between', 'greater_than', 'less_than', 'has_any', 'has_all', 'has_none',
        'has', 'not_has', 'is_set', 'is_not_set'];

    /** Builder-friendly operator names → the canonical operator they mean. */
    public const OPERATOR_ALIASES = ['has' => 'has_any', 'not_has' => 'has_none', 'is_set' => 'is_not_empty', 'is_not_set' => 'is_empty'];

    /** Normalises the many accepted "rules" shapes into [match, filters]. */
    public function normaliseRules(mixed $rules, ?string $match = null): array
    {
        if (is_array($rules) && (isset($rules['filters']) || isset($rules['rules']) || isset($rules['conditions']))) {
            $match = $rules['match'] ?? $rules['logic'] ?? $match;
            $rules = $rules['filters'] ?? $rules['rules'] ?? $rules['conditions'];
        }
        $filters = [];
        foreach ((array) $rules as $i => $row) {
            if (! is_array($row)) {
                continue;
            }
            $field = (string) ($row['field'] ?? $row['attribute'] ?? '');
            $op = (string) ($row['operator'] ?? $row['operation'] ?? 'equals');
            if ($field === '') {
                throw ValidationException::withMessages(["filters.$i.field" => 'Each rule needs a field.']);
            }
            if (! in_array($op, self::OPERATORS, true)) {
                throw ValidationException::withMessages(["filters.$i.operator" => "Unsupported operator \"$op\"."]);
            }
            $filters[] = array_filter([
                'field' => $field,
                'operator' => $op,
                'value' => $row['value'] ?? null,
                'key' => $row['key'] ?? null,
            ], fn ($v) => $v !== null);
        }
        $match = strtolower((string) $match);

        return [in_array($match, ['any', 'or'], true) ? 'any' : 'all', $filters];
    }

    public function applySegment(Builder $query, Segment $segment): Builder
    {
        $members = DB::table('segment_contacts')->select('contact_id')->where('segment_id', $segment->id);
        $pinned = (clone $members)->where('excluded', false);
        $excluded = (clone $members)->where('excluded', true);

        if ($segment->type === 'static') {
            return $query->whereIn('contacts.id', $pinned);
        }
        $filters = array_values(array_filter((array) ($segment->filters ?? []), 'is_array'));

        return $query->where(function (Builder $outer) use ($filters, $segment, $pinned) {
            if ($filters) {
                $outer->orWhere(fn (Builder $q) => $this->applyFilters($q, $filters, $segment->match === 'any' ? 'any' : 'all'));
            }
            $outer->orWhereIn('contacts.id', $pinned);
        })->whereNotIn('contacts.id', $excluded);
    }

    public function applyFilters(Builder $q, array $filters, string $match): Builder
    {
        foreach ($filters as $row) {
            $method = $match === 'any' ? 'orWhere' : 'where';
            $q->{$method}(fn (Builder $inner) => $this->applyFilter($inner, $row));
        }

        return $q;
    }

    /** Preview: {count, sample[]} for unsaved rules. */
    public function preview(string $match, array $filters, int $sampleSize = 10): array
    {
        $query = Contact::query();
        if ($filters) {
            $query->where(fn (Builder $q) => $this->applyFilters($q, $filters, $match));
        }

        return [
            'count' => (clone $query)->count(),
            'sample' => $query->with('tags:tags.id,tags.name')->latest()->limit($sampleSize)->get(),
        ];
    }

    public function count(Segment $segment): int
    {
        return $this->applySegment(Contact::query(), $segment)->count();
    }

    public function refreshCount(Segment $segment): Segment
    {
        $segment->forceFill(['contacts_count' => $this->count($segment)])->save();

        return $segment;
    }

    public function applyFilter(Builder $q, array $row): void
    {
        $field = (string) ($row['field'] ?? $row['attribute'] ?? '');
        $op = (string) ($row['operator'] ?? $row['operation'] ?? 'equals');
        $op = self::OPERATOR_ALIASES[$op] ?? $op;
        $value = $row['value'] ?? null;
        $valueless = in_array($op, ['is_empty', 'is_not_empty'], true);

        $attrKey = null;
        if (preg_match('/^attributes?[.:](.+)$/', $field, $m)) {
            $attrKey = $m[1];
            $field = 'attribute';
        } elseif (in_array($field, ['attribute', 'attributes'], true)) {
            $attrKey = isset($row['key']) ? (string) $row['key'] : null;
            $field = 'attribute';
        }

        if (! $valueless && ($value === null || (is_string($value) && trim($value) === '') || $value === [])) {
            $q->whereRaw('1 = 0'); // an incomplete rule matches nothing (safe for audiences)

            return;
        }

        switch ($field) {
            case 'tag':
            case 'tags':
                $names = array_values(array_filter(array_map('strval', (array) $value)));
                $sub = fn (array $n) => DB::table('contact_tag')->join('tags', 'tags.id', '=', 'contact_tag.tag_id')->select('contact_tag.contact_id')
                    ->where(fn ($t) => $t->whereIn('tags.id', $n)->orWhereIn('tags.name', $n));
                match ($op) {
                    'is_empty' => $q->whereNotIn('contacts.id', DB::table('contact_tag')->select('contact_id')),
                    'is_not_empty' => $q->whereIn('contacts.id', DB::table('contact_tag')->select('contact_id')),
                    'not_equals', 'not_in', 'has_none', 'not_contains' => $q->whereNotIn('contacts.id', $sub($names)),
                    'has_all' => (function () use ($q, $names, $sub) {
                        foreach ($names as $n) {
                            $q->whereIn('contacts.id', $sub([$n]));
                        }
                    })(),
                    default => $q->whereIn('contacts.id', $sub($names)),
                };

                return;

            case 'allow_campaign':
            case 'allowCampaign':
            case 'is_blocked':
                $column = $field === 'is_blocked' ? 'contacts.is_blocked' : 'contacts.allow_campaign';
                $bool = filter_var(is_bool($value) ? $value : strtolower((string) $value), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($bool === null || ! in_array($op, ['equals', 'not_equals'], true)) {
                    $q->whereRaw('1 = 0');

                    return;
                }
                $q->where($column, $op === 'equals' ? $bool : ! $bool);

                return;

            case 'created_at':
            case 'last_message_at':
                $this->applyDate($q, 'contacts.'.$field, $op, $value);

                return;

            case 'attribute':
                if ($attrKey === null || $attrKey === '') {
                    // Legacy shape: free-text search across all attributes.
                    $this->applyString($q, 'contacts.attributes', $op === 'equals' ? 'contains' : $op, $value);

                    return;
                }
                $column = DB::raw($this->jsonExtract('contacts.attributes', $attrKey));
                $this->applyString($q, $column, $op, $value);

                return;
        }

        $column = match ($field) {
            'name' => 'contacts.name',
            'phone', 'contact_no', 'wa_id' => 'contacts.wa_id',
            'email' => 'contacts.email',
            'source' => 'contacts.source',
            'country_code' => 'contacts.country_code',
            default => null,
        };
        if ($column === null) {
            $q->whereRaw('1 = 0');

            return;
        }
        if ($column === 'contacts.wa_id' && ! $valueless) {
            $value = is_array($value) ? array_map(fn ($v) => preg_replace('/\D/', '', (string) $v), $value) : preg_replace('/\D/', '', (string) $value);
        }
        $this->applyString($q, $column, $op, $value);
    }

    private function applyString(Builder $q, mixed $column, string $op, mixed $value): void
    {
        $list = array_values(array_map('strval', (array) $value));
        $str = is_array($value) ? (string) ($list[0] ?? '') : (string) $value;
        $like = addcslashes($str, '%_\\');

        match ($op) {
            'equals' => $q->where($column, $str),
            'not_equals' => $q->where(fn ($w) => $w->where($column, '!=', $str)->orWhereNull($column)),
            'contains' => $q->where($column, 'like', "%{$like}%"),
            'not_contains' => $q->where(fn ($w) => $w->where($column, 'not like', "%{$like}%")->orWhereNull($column)),
            'starts_with' => $q->where($column, 'like', "{$like}%"),
            'ends_with' => $q->where($column, 'like', "%{$like}"),
            'is_empty' => $q->where(fn ($w) => $w->whereNull($column)->orWhere($column, '')),
            'is_not_empty' => $q->whereNotNull($column)->where($column, '!=', ''),
            'in', 'has_any' => $q->whereIn($column, $list),
            'not_in', 'has_none' => $q->where(fn ($w) => $w->whereNotIn($column, $list)->orWhereNull($column)),
            'greater_than', 'after' => $q->where($column, '>', is_numeric($str) ? $str + 0 : $str),
            'less_than', 'before' => $q->where($column, '<', is_numeric($str) ? $str + 0 : $str),
            'between' => count($list) >= 2 ? $q->whereBetween($column, [$list[0], $list[1]]) : $q->whereRaw('1 = 0'),
            default => $q->whereRaw('1 = 0'),
        };
    }

    private function applyDate(Builder $q, string $column, string $op, mixed $value): void
    {
        $parse = function ($v) {
            try {
                return \Illuminate\Support\Carbon::parse((string) $v);
            } catch (\Throwable) {
                return null;
            }
        };
        if ($op === 'is_empty') {
            $q->whereNull($column);

            return;
        }
        if ($op === 'is_not_empty') {
            $q->whereNotNull($column);

            return;
        }
        // "in the last N days" shorthand: {operator: after, value: "-30d"}
        if (is_string($value) && preg_match('/^-(\d+)d$/', trim($value), $m)) {
            $value = now()->subDays((int) $m[1])->toIso8601String();
        }
        $list = (array) $value;
        $from = $parse($list[0] ?? null);
        if (! $from) {
            $q->whereRaw('1 = 0');

            return;
        }
        match ($op) {
            'before', 'less_than' => $q->where($column, '<', $from),
            'after', 'greater_than' => $q->where($column, '>', $from),
            'equals' => $q->whereDate($column, $from->toDateString()),
            'between' => ($to = $parse($list[1] ?? null)) ? $q->whereBetween($column, [$from, $to]) : $q->whereRaw('1 = 0'),
            default => $q->whereRaw('1 = 0'),
        };
    }

    private function jsonExtract(string $column, string $key): string
    {
        $path = '$."'.str_replace(['\\', '"'], ['\\\\', '\\"'], $key).'"';
        $path = str_replace("'", "''", $path);

        return DB::connection()->getDriverName() === 'sqlite'
            ? "json_extract({$column}, '{$path}')"
            : "JSON_UNQUOTE(JSON_EXTRACT({$column}, '{$path}'))";
    }
}
