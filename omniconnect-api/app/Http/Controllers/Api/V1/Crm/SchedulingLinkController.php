<?php

namespace App\Http\Controllers\Api\V1\Crm;

use App\Http\Controllers\Api\V1\CrudController;
use App\Models\SchedulingLink;
use App\Services\Crm\SchedulingService;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** /scheduling-links: services customers book on the public page. */
class SchedulingLinkController extends CrudController
{
    protected string $model = SchedulingLink::class;

    protected array $with = ['staff'];

    private ?array $staffIds = null;

    public function __construct(private SchedulingService $scheduling) {}

    protected function query(Request $request): Builder
    {
        return parent::query($request)->withCount('appointments');
    }

    protected function storeRules(Request $request): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'duration_minutes' => ['required', 'integer', 'between:5,480'],
            'buffer_minutes' => ['integer', 'between:0,240'],
            'min_notice_minutes' => ['integer', 'between:0,43200'],
            'max_days_ahead' => ['integer', 'between:1,365'],
            'is_active' => ['boolean'],
            'staff_ids' => ['required', 'array', 'min:1', 'max:100'],
            'staff_ids.*' => ['uuid', Rule::exists('staff_members', 'id')->where('business_id', Tenant::idOrFail())],
        ];
    }

    protected function updateRules(Request $request, Model $record): array
    {
        return collect($this->storeRules($request))->map(fn (array $rules) => ['sometimes', ...$rules])->all();
    }

    protected function beforeSave(Request $request, Model $record, array $data): array
    {
        $this->staffIds = $data['staff_ids'] ?? null;
        unset($data['staff_ids']);
        if (! $record->exists) {
            $data['slug'] = $this->scheduling->newSlug($data['name']);
        }

        return $data;
    }

    protected function afterSave(Request $request, Model $record, bool $created): void
    {
        if ($this->staffIds !== null) {
            $record->staff()->sync($this->staffIds);
        }
    }

    protected function transform(Model $record): array
    {
        return $this->scheduling->formatLink($record);
    }
}
