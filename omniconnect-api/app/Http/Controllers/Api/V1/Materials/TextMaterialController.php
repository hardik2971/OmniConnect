<?php

namespace App\Http\Controllers\Api\V1\Materials;

use App\Models\TextMaterial;
use Illuminate\Http\Request;

/** /text-materials — reusable text snippets for automations and sequences. */
class TextMaterialController extends MaterialCrudController
{
    protected string $model = TextMaterial::class;

    protected string $label = 'title';

    protected array $searchable = ['title', 'content'];

    protected array $sortable = ['created_at', 'updated_at', 'title'];

    protected function storeRules(Request $request): array
    {
        return [
            'title' => $this->uniqueLabelRule($request),
            'content' => ['required', 'string', 'max:4096'],
        ];
    }
}
