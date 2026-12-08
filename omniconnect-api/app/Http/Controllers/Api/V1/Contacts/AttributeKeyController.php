<?php

namespace App\Http\Controllers\Api\V1\Contacts;

use App\Http\Controllers\Api\V1\CrudController;
use App\Models\AttributeKey;
use App\Models\Contact;
use App\Services\Contacts\ContactService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** /attribute-keys — custom contact fields (max 50 per business). Renames/deletes are applied to contacts. */
class AttributeKeyController extends CrudController
{
    protected string $model = AttributeKey::class;

    protected array $sortable = ['created_at', 'updated_at', 'name'];

    protected string $defaultSort = 'name';

    public function names(Request $request): JsonResponse
    {
        return ApiResponse::success(AttributeKey::orderBy('name')->pluck('name'));
    }

    public function index(Request $request): JsonResponse
    {
        if (! $request->has('order')) {
            $request->query->set('order', 'asc');
        }

        return parent::index($request);
    }

    protected function storeRules(Request $request): array
    {
        return [
            'name' => ['required', 'string', 'max:100', 'regex:/^[^.$"\\\\]+$/u',
                Rule::unique('attribute_keys')->where('business_id', Tenant::id())->ignore($request->route('id'))],
            'type' => ['nullable', Rule::in(['text', 'number', 'date', 'dropdown', 'boolean'])],
            'options' => ['nullable', 'array', 'max:100'],
            'options.*' => ['string', 'max:100'],
        ];
    }

    protected function beforeSave(Request $request, Model $record, array $data): array
    {
        if (! $record->exists) {
            if (AttributeKey::count() >= ContactService::MAX_ATTRIBUTE_KEYS) {
                throw ValidationException::withMessages(['name' => 'ATTRIBUTE_LIMIT_REACHED: a business can have at most '.ContactService::MAX_ATTRIBUTE_KEYS.' attribute keys.']);
            }
            $data['created_by'] = $request->user()->id;
            $data['type'] ??= 'text';
        }
        if (isset($data['name'])) {
            $data['name'] = trim($data['name']);
        }
        if ($record->exists && isset($data['name']) && $data['name'] !== $record->name) {
            $this->renameOnContacts($record->name, $data['name']);
        }

        return $data;
    }

    public function bulk(Request $request): JsonResponse
    {
        $data = $request->validate(['names' => 'required|array|min:1|max:50', 'names.*' => 'string|max:100|regex:/^[^.$"\\\\]+$/u']);
        $names = array_values(array_unique(array_map('trim', $data['names'])));
        $existing = AttributeKey::whereIn('name', $names)->pluck('name')->all();
        $new = array_values(array_diff($names, $existing));
        if (AttributeKey::count() + count($new) > ContactService::MAX_ATTRIBUTE_KEYS) {
            throw ValidationException::withMessages(['names' => 'ATTRIBUTE_LIMIT_REACHED: a business can have at most '.ContactService::MAX_ATTRIBUTE_KEYS.' attribute keys.']);
        }
        foreach ($new as $name) {
            AttributeKey::create(['name' => $name, 'type' => 'text', 'created_by' => $request->user()->id]);
        }

        return ApiResponse::success(['created' => count($new), 'existing' => count($existing), 'items' => AttributeKey::whereIn('name', $names)->get()], 'Saved');
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $key = AttributeKey::findOrFail($id);
        DB::transaction(function () use ($key) {
            Contact::where('attributes', 'like', '%"'.addcslashes($key->name, '%_\\"').'"%')->chunkById(500, function ($contacts) use ($key) {
                foreach ($contacts as $c) {
                    $attrs = $c->getAttribute('attributes') ?? [];
                    if (array_key_exists($key->name, $attrs)) {
                        unset($attrs[$key->name]);
                        $c->forceFill(['attributes' => $attrs ?: null])->saveQuietly();
                    }
                }
            });
            $key->delete();
        });

        return ApiResponse::success(null, 'Deleted');
    }

    private function renameOnContacts(string $from, string $to): void
    {
        Contact::where('attributes', 'like', '%"'.addcslashes($from, '%_\\"').'"%')->chunkById(500, function ($contacts) use ($from, $to) {
            foreach ($contacts as $c) {
                $attrs = $c->getAttribute('attributes') ?? [];
                if (array_key_exists($from, $attrs)) {
                    $attrs[$to] = $attrs[$from];
                    unset($attrs[$from]);
                    $c->forceFill(['attributes' => $attrs])->saveQuietly();
                }
            }
        });
    }
}
