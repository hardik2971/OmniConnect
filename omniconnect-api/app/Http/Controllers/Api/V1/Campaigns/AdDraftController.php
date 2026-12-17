<?php

namespace App\Http\Controllers\Api\V1\Campaigns;

use App\Http\Controllers\Api\V1\CrudController;
use App\Models\MetaAdDraft;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** /ads/drafts — unfinished new ads, kept in this workspace only. Every field is optional until the ad is created. */
class AdDraftController extends CrudController
{
    protected string $model = MetaAdDraft::class;

    protected array $with = ['media', 'creator:id,name'];

    protected array $sortable = ['updated_at', 'created_at', 'name'];

    protected string $defaultSort = 'updated_at';

    protected function storeRules(Request $request): array
    {
        $tenant = fn (string $table) => Rule::exists($table, 'id')->where('business_id', Tenant::idOrFail());

        return [
            'name' => ['nullable', 'string', 'max:200'],
            'media_id' => ['nullable', 'uuid', $tenant('media_uploads')->where('media_type', 'image')],
            'data' => ['required', 'array'],
            'data.account_id' => ['nullable', 'uuid'],
            'data.page_id' => ['nullable', 'string', 'max:40'],
            'data.daily_budget' => ['nullable', 'string', 'max:20'],
            'data.ends_at' => ['nullable', 'string', 'max:40'],
            'data.age_min' => ['nullable', 'string', 'max:3'],
            'data.age_max' => ['nullable', 'string', 'max:3'],
            'data.gender' => ['nullable', Rule::in(['all', 'men', 'women'])],
            'data.special' => ['nullable', 'string', 'max:40'],
            'data.headline' => ['nullable', 'string', 'max:80'],
            'data.text' => ['nullable', 'string', 'max:2000'],
            'data.countries' => ['nullable', 'array', 'max:25'],
            'data.countries.*' => ['string', 'regex:/^[A-Z]{2}$/'],
        ];
    }

    protected function beforeSave(Request $request, Model $record, array $data): array
    {
        if (isset($data['data'])) {
            // Only the known fields are kept.
            $data['data'] = array_intersect_key($data['data'], array_flip(['account_id', 'page_id', 'daily_budget', 'ends_at', 'age_min', 'age_max', 'gender', 'special', 'headline', 'text', 'countries']));
        }

        return $record->exists ? $data : $data + ['created_by' => $request->user()->id];
    }

    protected function transform(Model $d): array
    {
        return ['id' => $d->id, 'name' => $d->name, 'data' => (object) ($d->data ?? []),
            'media' => $d->media ? ['id' => $d->media->id, 'url' => $d->media->publicUrl(), 'file_name' => $d->media->original_name] : null,
            'created_by' => $d->creator?->name, 'created_at' => $d->created_at?->toIso8601String(), 'updated_at' => $d->updated_at?->toIso8601String()];
    }
}
