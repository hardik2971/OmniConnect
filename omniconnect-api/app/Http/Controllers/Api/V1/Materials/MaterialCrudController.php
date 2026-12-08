<?php

namespace App\Http\Controllers\Api\V1\Materials;

use App\Http\Controllers\Api\V1\CrudController;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Shared base for reply/automation "materials": unique label per business, created_by stamping, label lists. */
abstract class MaterialCrudController extends CrudController
{
    /** Label column (title | name) — unique per business. */
    protected string $label = 'name';

    protected function uniqueLabelRule(Request $request): array
    {
        $table = (new $this->model)->getTable();

        return ['required', 'string', 'max:255', Rule::unique($table, $this->label)->where('business_id', Tenant::id())->ignore($request->route('id'))];
    }

    protected function beforeSave(Request $request, Model $record, array $data): array
    {
        if (! $record->exists) {
            $data['created_by'] = $request->user()->id;
        }
        if (isset($data[$this->label])) {
            $data[$this->label] = trim($data[$this->label]);
        }

        return $data;
    }

    /** GET /names | /titles — plain list of labels (with ids) for pickers. */
    public function labels(Request $request): JsonResponse
    {
        return ApiResponse::success($this->model::query()->orderBy($this->label)->limit(1000)->get(['id', $this->label]));
    }
}
