<?php

namespace App\Http\Controllers\Api\V1\Materials;

use App\Models\ContactAttributeMaterial;
use App\Services\Contacts\ContactService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/** /contact-attribute-materials — named sets of contact attribute values applied by automations. */
class ContactAttributeMaterialController extends MaterialCrudController
{
    protected string $model = ContactAttributeMaterial::class;

    protected function storeRules(Request $request): array
    {
        return [
            'name' => $this->uniqueLabelRule($request),
            'attributes' => ['required', 'array', 'min:1', 'max:50'],
            'attributes.*.attribute' => ['required_without:attributes.*.key', 'nullable', 'string', 'max:100'],
            'attributes.*.key' => ['nullable', 'string', 'max:100'],
            'attributes.*.value' => ['present', 'nullable', 'string', 'max:1000'],
        ];
    }

    protected function beforeSave(Request $request, Model $record, array $data): array
    {
        if (isset($data['attributes'])) {
            $rows = array_values(array_map(fn ($a) => ['attribute' => trim($a['attribute'] ?? $a['key']), 'value' => (string) ($a['value'] ?? '')], $data['attributes']));
            app(ContactService::class)->ensureAttributeKeys(array_values(array_unique(array_column($rows, 'attribute'))));
            $data['attributes'] = $rows;
        }

        return parent::beforeSave($request, $record, $data);
    }
}
