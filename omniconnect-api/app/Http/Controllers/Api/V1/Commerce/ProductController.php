<?php

namespace App\Http\Controllers\Api\V1\Commerce;

use App\Http\Controllers\Api\V1\CrudController;
use App\Models\Product;
use App\Services\Commerce\CommerceConstants;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Commerce → Products: merchant catalog CRUD. */
class ProductController extends CrudController
{
    protected string $model = Product::class;

    protected array $searchable = ['name', 'sku'];

    protected array $filterable = ['availability'];

    protected array $sortable = ['created_at', 'updated_at', 'name', 'price'];

    protected function storeRules(Request $request): array
    {
        return [
            'name' => ['required', 'string', 'max:255', 'regex:/\S/'],
            'sku' => ['nullable', 'string', 'max:100'],
            'price' => ['nullable', 'numeric', 'min:0', 'max:'.CommerceConstants::PRODUCT_PRICE_MAX],
            'currency' => ['nullable', 'string', 'max:8'],
            'description' => ['nullable', 'string', 'max:'.CommerceConstants::PRODUCT_DESCRIPTION_MAX_LENGTH],
            'image_url' => ['nullable', 'string', 'max:2048'],
            'availability' => ['sometimes', 'string', Rule::in(CommerceConstants::PRODUCT_AVAILABILITY)],
        ];
    }

    protected function beforeSave(Request $request, Model $record, array $data): array
    {
        if (isset($data['name'])) {
            $data['name'] = trim((string) preg_replace('/\s+/', ' ', $data['name']));
        }
        if (array_key_exists('description', $data) && is_string($data['description'])) {
            $data['description'] = trim(preg_replace("/[ \t]+/", ' ', str_replace("\r\n", "\n", $data['description']))) ?: null;
        }
        if (isset($data['currency'])) {
            $data['currency'] = strtoupper($data['currency']);
        }
        if (! $record->exists) {
            $data['created_by'] = $request->user()->id;
        }

        return $data;
    }
}
