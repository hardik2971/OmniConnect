<?php

namespace App\Services\Campaigns;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Segment;
use App\Services\Contacts\SegmentService;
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

    /**
     * Ids of the audience's contacts who allow campaigns and aren't blocked, whatever channel reaches them (a Telegram
     * contact may have no number). Two contacts with the same number count once. Used by campaigns on several channels.
     */
    public function consentedContactIds(array $spec): array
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
                    if ($number !== null) {
                        if (isset($seenNumbers[$number])) {
                            continue;
                        }
                        $seenNumbers[$number] = true;
                    }
                    $ids[] = $row->id;
                }
            });

        return $ids;
    }

    /** Audience-wide counts for the wizard. */
    public function counts(array $spec): array
    {
        $empty = ['audience_total' => 0, 'eligible_count' => 0, 'opted_out_count' => 0, 'blocked_count' => 0, 'invalid_number_count' => 0, 'window_open_count' => 0];
        $query = $this->baseQuery($spec);
        if (! $query) {
            return $empty;
        }
        $total = (clone $query)->count();
        $optedOut = (clone $query)->where(fn ($q) => $q->where('contacts.allow_campaign', false)->orWhereNull('contacts.allow_campaign'))->count();
        $blocked = (clone $query)->where('contacts.allow_campaign', true)->where('contacts.is_blocked', true)->count();
        $eligibleIds = $this->eligibleContactIds($spec);
        $eligible = count($eligibleIds);
        $invalid = max(0, $total - $optedOut - $blocked - $eligible);

        return [
            'audience_total' => $total,
            'eligible_count' => $eligible,
            'opted_out_count' => $total - $eligible,
            'blocked_count' => $blocked,
            'invalid_number_count' => $invalid,
            'window_open_count' => $this->windowOpenCount($eligibleIds),
        ];
    }

    /** How many of these contacts wrote in the last 24 hours, so a message that is not a template can reach them. */
    public function windowOpenCount(array $contactIds): int
    {
        $n = 0;
        foreach (array_chunk($contactIds, 1000) as $chunk) {
            $n += Conversation::withTrashed()->whereIn('contact_id', $chunk)->where('channel', Conversation::WHATSAPP)
                ->where('window_expires_at', '>', now())->distinct()->count('contact_id');
        }

        return $n;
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

    /**
     * Static segments use their member rows; dynamic ones their filters plus pinned members, minus exclusions.
     * Delegates to the segment engine so a campaign reaches exactly the contacts the segment screen counts.
     */
    private function applySegment(Builder $query, Segment $segment): Builder
    {
        return app(SegmentService::class)->applySegment($query, $segment);
    }

    /**
     * One filter row ({field|attribute, operator|operation, value}), with the segment engine's semantics.
     * An untranslatable row matches nothing rather than everything — the safe direction for an audience.
     */
    public function applyFilter(Builder $q, array $row): void
    {
        app(SegmentService::class)->applyFilter($q, $row);
    }
}
