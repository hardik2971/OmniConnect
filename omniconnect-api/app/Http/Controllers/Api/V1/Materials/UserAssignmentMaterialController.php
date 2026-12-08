<?php

namespace App\Http\Controllers\Api\V1\Materials;

use App\Models\BusinessUser;
use App\Models\UserAssignmentMaterial;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** /user-assignment-materials — "assign to agent X" presets for automations. */
class UserAssignmentMaterialController extends MaterialCrudController
{
    protected string $model = UserAssignmentMaterial::class;

    protected array $searchable = ['name', 'description'];

    protected array $with = ['assignedUser:id,name,email'];

    protected function storeRules(Request $request): array
    {
        return [
            'name' => $this->uniqueLabelRule($request),
            'description' => ['nullable', 'string', 'max:1000'],
            'assigned_to' => ['required', 'uuid'],
        ];
    }

    protected function beforeSave(Request $request, Model $record, array $data): array
    {
        if (isset($data['assigned_to']) && ! BusinessUser::where('business_id', Tenant::idOrFail())->where('user_id', $data['assigned_to'])->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['assigned_to' => 'Choose an active member of this business.']);
        }

        return parent::beforeSave($request, $record, $data);
    }
}
