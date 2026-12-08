<?php

namespace App\Http\Controllers\Api\V1\FeatureFlags;

use App\Http\Controllers\Api\V1\CrudController;
use App\Models\FeatureFlag;
use App\Support\ApiResponse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /feature-flags — global product flags (port of feature-flag.*). Writes: administrators. */
class FeatureFlagController extends CrudController
{
    protected string $model = FeatureFlag::class;

    protected array $searchable = ['key', 'name'];

    protected array $filterable = ['enabled'];

    protected array $sortable = ['name', 'key', 'enabled', 'created_at', 'updated_at'];

    protected string $defaultSort = 'name';

    protected function storeRules(Request $request): array
    {
        return [
            'key' => ['required', 'string', 'max:255', 'regex:/^[a-zA-Z0-9_]+$/', 'unique:feature_flags,key'],
            'name' => ['required', 'string', 'min:1', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'enabled' => ['sometimes', 'boolean'],
        ];
    }

    protected function updateRules(Request $request, Model $record): array
    {
        return [
            'name' => ['sometimes', 'string', 'min:1', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'enabled' => ['sometimes', 'boolean'],
        ];
    }

    protected function beforeSave(Request $request, Model $record, array $data): array
    {
        if (! $record->exists) {
            $data['enabled'] = (bool) ($data['enabled'] ?? false);
            $data['created_by'] = $request->user()?->id;
        }

        return $data;
    }

    public function index(Request $request): JsonResponse
    {
        if (! $request->has('order') && ! $request->has('sort')) {
            $request->query->set('order', 'asc');
        }

        return parent::index($request);
    }

    public function toggle(string $id): JsonResponse
    {
        $flag = FeatureFlag::query()->findOrFail($id);
        $flag->update(['enabled' => ! $flag->enabled]);

        return ApiResponse::success($flag->fresh(), 'Flag toggled successfully.');
    }

    /** Unknown keys evaluate to enabled: only an existing flag that is off closes the gate. */
    public function evaluate(Request $request): JsonResponse
    {
        $data = $request->validate(['key' => ['required', 'string', 'min:1', 'max:255']]);
        $flag = FeatureFlag::query()->where('key', $data['key'])->first();

        return ApiResponse::success([
            'key' => $data['key'],
            'enabled' => $flag ? $flag->enabled : true,
            'reason' => $flag ? ($flag->enabled ? 'enabled' : 'disabled') : 'not_found',
        ], 'Flag evaluated successfully.');
    }
}
