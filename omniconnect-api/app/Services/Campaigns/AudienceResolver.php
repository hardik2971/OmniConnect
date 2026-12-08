<?php

namespace App\Services\Campaigns;

use App\Models\Contact;
use App\Models\Segment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Resolves a campaign audience (segment / contact list / all contacts / tags) to contacts, in the
 * current tenant. Port of campaign.service audience helpers + utils/contact-filter.util.
 *
 * Eligible = allow_campaign AND NOT is_blocked AND a valid WhatsApp number; results are deduped.
 * Spec keys: audience_type, segment_id, contact_ids[], tag_ids[].
 */
class AudienceResolver
{
    /** Contacts the audience covers, before opt-in/blocked/number checks — null when it resolves to nothing. */
    public function baseQuery(array $spec): ?Builder
    {
        $query = Contact::query();

        switch ($spec['audience_type'] ?? null) {
            case 'all_contacts':
                return $query;
            case 'contact_list':
                $ids = array_values(array_unique(array_filter((array) ($spec['contact_ids'] ?? []), 'is_string')));

                return $ids ? $query->whereIn('contacts.id', $ids) : null;
            case 'tags':
                $tagIds = array_values(array_filter((array) ($spec['tag_ids'] ?? []), 'is_string'));
                if (! $tagIds) {
                    return null;
                }

                return $query->whereIn('contacts.id', DB::table('contact_tag')->select('contact_id')->whereIn('tag_id', $tagIds));
            case 'segment':
                if (empty($spec['segment_id'])) {
                    return null;
                }
                $segment = Segment::query()->find($spec['segment_id']);

                return $segment ? $this->applySegment($query, $segment) : null;
            default:
                return null;
        }
    }

    /** Deduped ids of eligible contacts, in a stable order. */
    public function eligibleContactIds(array $spec): array
    {
        $query = $this->baseQuery($spec);
        if (! $query) {
            return [];
        }
        $ids = [];
        $seenNumbers = [];
        $query->where('contacts.allow_campaign', true)->where('contacts.is_blocked', false)
            ->orderBy('contacts.created_at')->orderBy('contacts.id')
            ->select(['contacts.id', 'contacts.wa_id'])
            ->chunk(1000, function ($rows) use (&$ids, &$seenNumbers) {
                foreach ($rows as $row) {
                    $number = self::normalizeNumber($row->wa_id);
                    if ($number === null || isset($seenNumbers[$number])) {
                        continue;
                    }
                    $seenNumbers[$number] = true;
                    $ids[] = $row->id;
                }
            });

        return $ids;
    }

    /** Audience-wide counts for the wizard. */
    public function counts(array $spec): array
    {
        $empty = ['audience_total' => 0, 'eligible_count' => 0, 'opted_out_count' => 0, 'blocked_count' => 0, 'invalid_number_count' => 0];
        $query = $this->baseQuery($spec);
        if (! $query) {
            return $empty;
        }
        $total = (clone $query)->count();
        $optedOut = (clone $query)->where(fn ($q) => $q->where('contacts.allow_campaign', false)->orWhereNull('contacts.allow_campaign'))->count();
        $blocked = (clone $query)->where('contacts.allow_campaign', true)->where('contacts.is_blocked', true)->count();
        $eligible = count($this->eligibleContactIds($spec));
        $invalid = max(0, $total - $optedOut - $blocked - $eligible);

        return [
            'audience_total' => $total,
            'eligible_count' => $eligible,
            'opted_out_count' => $total - $eligible,
            'blocked_count' => $blocked,
            'invalid_number_count' => $invalid,
        ];
    }

    /** Ids of the audience's ineligible ("invalid") contacts: opted out, blocked or with an unusable number. */
    public function invalidContactIds(array $spec): array
    {
        $query = $this->baseQuery($spec);
        if (! $query) {
            return [];
        }
        $eligible = array_flip($this->eligibleContactIds($spec));
        $ids = [];
        $query->select(['contacts.id'])->orderBy('contacts.id')->chunk(1000, function ($rows) use (&$ids, $eligible) {
            foreach ($rows as $row) {
                if (! isset($eligible[$row->id])) {
                    $ids[] = $row->id;
                }
            }
        });

        return $ids;
    }

    /** Digits-only international number, or null when it can't be a WhatsApp id. */
    public static function normalizeNumber(?string $waId): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $waId);

        return strlen($digits) >= 8 && strlen($digits) <= 15 ? $digits : null;
    }

    /** Static segments use their member rows; dynamic ones their filters plus pinned members, minus exclusions. */
    private function applySegment(Builder $query, Segment $segment): Builder
    {
        $members = DB::table('segment_contacts')->select('contact_id')->where('segment_id', $segment->id);
        $pinned = (clone $members)->where('excluded', false);
        $excluded = (clone $members)->where('excluded', true);

        if ($segment->type === 'static') {
            return $query->whereIn('contacts.id', $pinned);
        }

        $filters = array_values(array_filter((array) ($segment->filters ?? []), 'is_array'));
        $match = $segment->match === 'any' ? 'any' : 'all';

        return $query->where(function (Builder $outer) use ($filters, $match, $pinned) {
            if ($filters) {
                $outer->orWhere(function (Builder $q) use ($filters, $match) {
                    foreach ($filters as $row) {
                        $method = $match === 'any' ? 'orWhere' : 'where';
                        $q->{$method}(fn (Builder $inner) => $this->applyFilter($inner, $row));
                    }
                });
            }
            $outer->orWhereIn('contacts.id', $pinned);
        })->whereNotIn('contacts.id', $excluded);
    }

    /**
     * One filter row ({field|attribute, operator|operation, value}). An untranslatable row matches
     * nothing rather than everything — the safe direction for a campaign audience.
     */
    public function applyFilter(Builder $q, array $row): void
    {
        $field = (string) ($row['field'] ?? $row['attribute'] ?? '');
        $op = (string) ($row['operator'] ?? $row['operation'] ?? 'equals');
        $value = is_scalar($row['value'] ?? null) ? (string) $row['value'] : '';
        $valueless = in_array($op, ['is_empty', 'is_not_empty'], true);

        if (! $valueless && trim($value) === '') {
            $q->whereRaw('1 = 0');

            return;
        }

        $column = match ($field) {
            'name' => 'contacts.name',
            'phone', 'contact_no', 'wa_id' => 'contacts.wa_id',
            'email' => 'contacts.email',
            'source' => 'contacts.source',
            'allow_campaign', 'allowCampaign' => 'allow_campaign',
            'attribute', 'attributes' => 'attributes',
            'tag', 'tags' => 'tag',
            default => null,
        };

        if ($column === null) {
            $q->whereRaw('1 = 0');

            return;
        }

        if ($column === 'allow_campaign') {
            $v = strtolower(trim($value));
            if ($op !== 'equals' || ! in_array($v, ['true', '1', 'yes', 'false', '0', 'no'], true)) {
                $q->whereRaw('1 = 0');

                return;
            }
            $q->where('contacts.allow_campaign', in_array($v, ['true', '1', 'yes'], true));

            return;
        }

        if ($column === 'tag') {
            $tagQuery = DB::table('contact_tag')->join('tags', 'tags.id', '=', 'contact_tag.tag_id')
                ->select('contact_tag.contact_id')
                ->where(fn ($t) => $t->where('tags.id', $value)->orWhere('tags.name', $value));
            in_array($op, ['not_equals', 'is_empty'], true)
                ? $q->whereNotIn('contacts.id', $tagQuery)
                : $q->whereIn('contacts.id', $tagQuery);

            return;
        }

        if ($column === 'contacts.wa_id' && ! $valueless) {
            $value = preg_replace('/\D/', '', $value);
        }
        if ($column === 'attributes') {
            $column = 'contacts.attributes';
            if (! $valueless) {
                // JSON stored as text: match against the serialized key/value pairs.
                $op = $op === 'equals' ? 'contains_quoted' : $op;
            }
        }

        $like = addcslashes($value, '%_\\');
        match ($op) {
            'contains' => $q->where($column, 'like', "%{$like}%"),
            'contains_quoted' => $q->where($column, 'like', '%"'.$like.'"%'),
            'equals' => $q->where($column, $value),
            'not_equals' => $q->where(fn ($w) => $w->where($column, '!=', $value)->orWhereNull($column)),
            'starts_with' => $q->where($column, 'like', "{$like}%"),
            'ends_with' => $q->where($column, 'like', "%{$like}"),
            'is_empty' => $q->where(fn ($w) => $w->whereNull($column)->orWhere($column, '')),
            'is_not_empty' => $q->whereNotNull($column)->where($column, '!=', ''),
            default => $q->whereRaw('1 = 0'),
        };
    }
}
