<?php

namespace App\Http\Controllers\Api\V1\Materials;

use App\Models\BusinessUser;
use App\Models\NotificationMaterial;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** /notification-materials — "notify these members" presets for automations. */
class NotificationMaterialController extends MaterialCrudController
{
    protected string $model = NotificationMaterial::class;

    protected string $label = 'title';

    protected array $searchable = ['title'];

    protected array $sortable = ['created_at', 'updated_at', 'title'];

    protected function storeRules(Request $request): array
    {
        return [
            'title' => $this->uniqueLabelRule($request),
            'user_ids' => ['required', 'array', 'min:1', 'max:100'],
            'user_ids.*' => ['uuid'],
        ];
    }

    protected function beforeSave(Request $request, Model $record, array $data): array
    {
        if (isset($data['user_ids'])) {
            $ids = array_values(array_unique($data['user_ids']));
            $valid = BusinessUser::where('business_id', Tenant::idOrFail())->whereIn('user_id', $ids)->where('is_active', true)->count();
            if ($valid !== count($ids)) {
                throw ValidationException::withMessages(['user_ids' => 'Every recipient must be an active member of this business.']);
            }
            $data['user_ids'] = $ids;
        }

        return parent::beforeSave($request, $record, $data);
    }
}
