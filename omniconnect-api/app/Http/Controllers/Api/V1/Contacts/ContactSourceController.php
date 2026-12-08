<?php

namespace App\Http\Controllers\Api\V1\Contacts;

use App\Http\Controllers\Api\V1\CrudController;
use App\Models\Contact;
use App\Models\ContactSource;
use App\Services\Contacts\ContactService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** /contact-sources — where contacts came from. System sources (App, WhatsApp, Import, Shopify, HubSpot) are read-only. */
class ContactSourceController extends CrudController
{
    protected string $model = ContactSource::class;

    protected string $defaultSort = 'name';

    public function index(Request $request): JsonResponse
    {
        app(ContactService::class)->ensureSystemSources();
        if (! $request->has('order')) {
            $request->query->set('order', 'asc');
        }

        return parent::index($request);
    }

    protected function transform(Model $record): mixed
    {
        return [
            'id' => $record->id,
            'name' => $record->name,
            'is_system' => (bool) $record->is_system,
            'contacts_count' => Contact::where('source', $record->name)->count(),
            'created_at' => $record->created_at?->toIso8601String(),
            'updated_at' => $record->updated_at?->toIso8601String(),
        ];
    }

    protected function storeRules(Request $request): array
    {
        return ['name' => ['required', 'string', 'max:100']];
    }

    protected function beforeSave(Request $request, Model $record, array $data): array
    {
        if ($record->exists && $record->is_system) {
            throw ValidationException::withMessages(['name' => 'System sources cannot be renamed.']);
        }
        $name = trim(preg_replace('/\s+/', ' ', $data['name'] ?? $record->name));
        $normalized = ContactService::normalizeSource($name);
        $dupe = ContactSource::where('normalized_name', $normalized)->when($record->exists, fn ($q) => $q->where('id', '!=', $record->id))->exists();
        if ($dupe) {
            throw ValidationException::withMessages(['name' => 'A source with this name already exists.']);
        }
        if ($record->exists && $record->name !== $name) {
            Contact::where('source', $record->name)->update(['source' => $name]);
        }

        return ['name' => $name, 'normalized_name' => $normalized, 'is_system' => $record->exists ? $record->is_system : false];
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $source = ContactSource::findOrFail($id);
        if ($source->is_system) {
            throw ValidationException::withMessages(['source' => 'System sources cannot be deleted.']);
        }
        DB::transaction(function () use ($source) {
            Contact::where('source', $source->name)->update(['source' => null]);
            $source->delete();
        });

        return ApiResponse::success(null, 'Deleted');
    }
}
