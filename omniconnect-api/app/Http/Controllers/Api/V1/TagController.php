<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Tag;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Reference implementation of a simple tenant resource on top of CrudController. */
class TagController extends CrudController
{
    protected string $model = Tag::class;

    protected array $searchable = ['name', 'description'];

    protected function storeRules(Request $request): array
    {
        $id = $request->route('id');

        return [
            'name' => ['required', 'string', 'max:100',
                Rule::unique('tags')->where('business_id', Tenant::id())->ignore($id)],
            'color' => ['nullable', 'string', 'max:16'],
            'description' => ['nullable', 'string', 'max:255'],
        ];
    }

    protected function beforeSave(Request $request, Model $record, array $data): array
    {
        if (! $record->exists) {
            $data['created_by'] = $request->user()->id;
        }

        return $data;
    }
}
