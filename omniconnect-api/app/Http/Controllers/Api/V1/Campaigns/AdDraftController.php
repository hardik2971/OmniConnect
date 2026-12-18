<?php

namespace App\Http\Controllers\Api\V1\Campaigns;

use App\Http\Controllers\Api\V1\CrudController;
use App\Models\MediaUpload;
use App\Models\MetaAdDraft;
use App\Services\Ads\MetaAdBuilder;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * /ads/drafts — unfinished new ads, kept in this workspace only. Every field is optional until the ad is created.
 * A draft of the first form (one ad) has flat fields; a draft of a whole campaign has version 2 with its ad sets and ads.
 */
class AdDraftController extends CrudController
{
    protected string $model = MetaAdDraft::class;

    protected array $with = ['media', 'creator:id,name'];

    protected array $sortable = ['updated_at', 'created_at', 'name'];

    protected string $defaultSort = 'updated_at';

    /** Fields kept at the top of data. */
    private const KEYS = ['account_id', 'page_id', 'daily_budget', 'ends_at', 'age_min', 'age_max', 'gender', 'special', 'headline', 'text', 'countries',
        'version', 'objective', 'budget', 'starts_at', 'pixel_id', 'conversion_event', 'lead_form_id', 'ad_sets'];

    protected function storeRules(Request $request): array
    {
        $tenant = fn (string $table) => Rule::exists($table, 'id')->where('business_id', Tenant::idOrFail());
        $text = fn (int $max) => ['nullable', 'string', "max:$max"];

        return [
            'name' => ['nullable', 'string', 'max:200'],
            'media_id' => ['nullable', 'uuid', $tenant('media_uploads')->whereIn('media_type', ['image', 'video'])],
            'data' => ['required', 'array'],
            'data.account_id' => ['nullable', 'uuid'],
            'data.page_id' => $text(40),
            'data.daily_budget' => $text(20),
            'data.ends_at' => $text(40),
            'data.age_min' => $text(3),
            'data.age_max' => $text(3),
            'data.gender' => ['nullable', Rule::in(['all', 'men', 'women'])],
            'data.special' => $text(40),
            'data.headline' => $text(100),
            'data.text' => $text(2000),
            'data.countries' => ['nullable', 'array', 'max:25'],
            'data.countries.*' => ['string', 'regex:/^[A-Z]{2}$/'],
            // A whole campaign.
            'data.version' => ['nullable', 'integer', 'in:1,2'],
            'data.objective' => ['nullable', Rule::in(array_keys(MetaAdBuilder::GOALS))],
            'data.budget' => ['nullable', 'array'],
            'data.budget.level' => ['nullable', Rule::in(['campaign', 'ad_set'])],
            'data.budget.type' => ['nullable', Rule::in(['daily', 'lifetime'])],
            'data.budget.amount' => $text(20),
            'data.budget.bid_strategy' => ['nullable', Rule::in(['lowest_cost', 'cost_cap'])],
            'data.budget.bid_amount' => $text(20),
            'data.starts_at' => $text(40),
            'data.pixel_id' => $text(30),
            'data.conversion_event' => ['nullable', Rule::in(MetaAdBuilder::CONVERSION_EVENTS)],
            'data.lead_form_id' => $text(30),
            'data.ad_sets' => ['nullable', 'array', 'max:10'],
            'data.ad_sets.*.name' => $text(200),
            'data.ad_sets.*.countries' => ['nullable', 'array', 'max:25'],
            'data.ad_sets.*.countries.*' => ['string', 'regex:/^[A-Z]{2}$/'],
            'data.ad_sets.*.age_min' => $text(3),
            'data.ad_sets.*.age_max' => $text(3),
            'data.ad_sets.*.gender' => ['nullable', Rule::in(['all', 'men', 'women'])],
            'data.ad_sets.*.budget' => $text(20),
            // Who and where, as the ad builder keeps them.
            'data.ad_sets.*.interests' => ['nullable', 'array', 'max:50'],
            'data.ad_sets.*.interests.*.id' => $text(30),
            'data.ad_sets.*.interests.*.name' => $text(200),
            'data.ad_sets.*.locations' => ['nullable', 'array', 'max:50'],
            'data.ad_sets.*.locations.*.key' => $text(40),
            'data.ad_sets.*.locations.*.name' => $text(200),
            'data.ad_sets.*.locations.*.type' => ['nullable', Rule::in(['city', 'region'])],
            'data.ad_sets.*.locations.*.country_code' => $text(2),
            'data.ad_sets.*.locations.*.radius' => ['nullable', 'numeric', 'between:0,100'],
            'data.ad_sets.*.saved_audience_id' => $text(30),
            'data.ad_sets.*.audiences' => ['nullable', 'array', 'max:20'],
            'data.ad_sets.*.audiences.*.id' => $text(30),
            'data.ad_sets.*.audiences.*.name' => $text(200),
            'data.ad_sets.*.excluded_audiences' => ['nullable', 'array', 'max:20'],
            'data.ad_sets.*.excluded_audiences.*.id' => $text(30),
            'data.ad_sets.*.excluded_audiences.*.name' => $text(200),
            'data.ad_sets.*.placements' => ['nullable', 'array'],
            'data.ad_sets.*.placements.mode' => ['nullable', Rule::in(['automatic', 'manual'])],
            'data.ad_sets.*.placements.positions' => ['nullable', 'array', 'max:10'],
            'data.ad_sets.*.placements.positions.*' => ['string', 'max:40'],
            'data.ad_sets.*.ads' => ['nullable', 'array', 'max:10'],
            'data.ad_sets.*.ads.*.name' => $text(200),
            'data.ad_sets.*.ads.*.media_id' => ['nullable', 'uuid', $tenant('media_uploads')->whereIn('media_type', ['image', 'video'])],
            'data.ad_sets.*.ads.*.cover_media_id' => ['nullable', 'uuid', $tenant('media_uploads')->where('media_type', 'image')],
            'data.ad_sets.*.ads.*.text' => $text(2000),
            'data.ad_sets.*.ads.*.headline' => $text(100),
            'data.ad_sets.*.ads.*.description' => $text(255),
            'data.ad_sets.*.ads.*.cta' => $text(40),
            'data.ad_sets.*.ads.*.link' => $text(2000),
            'data.ad_sets.*.ads.*.url_tags' => $text(500),
        ];
    }

    protected function beforeSave(Request $request, Model $record, array $data): array
    {
        if (isset($data['data'])) {
            // Only the known fields are kept.
            $data['data'] = array_intersect_key($data['data'], array_flip(self::KEYS));
            if (isset($data['data']['ad_sets'])) {
                // Validated data is built rule by rule: lists back in the order sent.
                ksort($data['data']['ad_sets']);
                $data['data']['ad_sets'] = array_values(array_map(function (array $set) {
                    if (isset($set['ads'])) {
                        ksort($set['ads']);
                        $set['ads'] = array_values($set['ads']);
                    }

                    return $set;
                }, $data['data']['ad_sets']));
            }
        }

        return $record->exists ? $data : $data + ['created_by' => $request->user()->id];
    }

    protected function transform(Model $d): array
    {
        return ['id' => $d->id, 'name' => $d->name, 'data' => (object) ($d->data ?? []),
            'media' => $d->media ? ['id' => $d->media->id, 'url' => $d->media->publicUrl(), 'file_name' => $d->media->original_name] : null,
            'files' => $this->files($d), 'objective' => $d->data['objective'] ?? 'whatsapp',
            'created_by' => $d->creator?->name, 'created_at' => $d->created_at?->toIso8601String(), 'updated_at' => $d->updated_at?->toIso8601String()];
    }

    /** The pictures and videos the ads of a whole-campaign draft use, by id. */
    private function files(MetaAdDraft $d): object
    {
        $ids = collect($d->data['ad_sets'] ?? [])->flatMap(fn ($s) => collect($s['ads'] ?? [])->flatMap(fn ($ad) => array_filter([$ad['media_id'] ?? null, $ad['cover_media_id'] ?? null])))->unique()->values();

        return (object) ($ids->isEmpty() ? [] : MediaUpload::whereIn('id', $ids)->get()
            ->mapWithKeys(fn (MediaUpload $m) => [$m->id => ['id' => $m->id, 'url' => $m->publicUrl(), 'file_name' => $m->original_name, 'media_type' => $m->media_type]])->all());
    }
}
