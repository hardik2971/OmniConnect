<?php

namespace App\Http\Controllers\Api\V1\Inbox;

use App\Http\Controllers\Api\V1\Materials\MaterialCrudController;
use App\Models\CannedResponse;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** /canned-responses — quick replies (typed with "/shortcut" in the composer). */
class CannedResponseController extends MaterialCrudController
{
    protected string $model = CannedResponse::class;

    protected string $label = 'title';

    protected array $searchable = ['title', 'shortcut', 'body'];

    protected array $sortable = ['created_at', 'updated_at', 'title', 'shortcut'];

    protected function storeRules(Request $request): array
    {
        return [
            'title' => ['required', 'string', 'max:100', Rule::unique('canned_responses')->where('business_id', Tenant::id())->ignore($request->route('id'))],
            'shortcut' => ['nullable', 'string', 'max:50', 'regex:/^[a-z0-9_\-]+$/i'],
            'body' => ['required', 'string', 'max:4096'],
        ];
    }

    protected function beforeSave(Request $request, Model $record, array $data): array
    {
        if (isset($data['shortcut'])) {
            $data['shortcut'] = strtolower(ltrim($data['shortcut'], '/'));
        }

        return parent::beforeSave($request, $record, $data);
    }
}
