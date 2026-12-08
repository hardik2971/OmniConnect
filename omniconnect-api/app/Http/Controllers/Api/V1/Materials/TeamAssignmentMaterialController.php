<?php

namespace App\Http\Controllers\Api\V1\Materials;

use App\Models\Team;
use App\Models\TeamAssignmentMaterial;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/** /team-assignment-materials — "route to team X" presets for automations. */
class TeamAssignmentMaterialController extends MaterialCrudController
{
    protected string $model = TeamAssignmentMaterial::class;

    protected array $searchable = ['name', 'description'];

    protected array $with = ['assignedTeam:id,name'];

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
        if (isset($data['assigned_to'])) {
            Team::findOrFail($data['assigned_to']);
        }

        return parent::beforeSave($request, $record, $data);
    }
}
