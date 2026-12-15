<?php

namespace App\Http\Controllers\Api\V1\Inbox;

use App\Http\Controllers\Api\V1\Materials\MaterialCrudController;
use App\Models\CannedResponse;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** /canned-responses — quick replies (typed with "/shortcut" in the composer). */
class CannedResponseController extends MaterialCrudController
{
    protected string $model = CannedResponse::class;

    protected string $label = 'title';

    protected array $searchable = ['title', 'shortcut', 'body'];

    protected array $filterable = ['is_active', 'auto_reply'];

    protected array $sortable = ['created_at', 'updated_at', 'title', 'shortcut', 'usage_count'];

    /** Counts a use (inserted in the composer or sent), for the "Most used" list. */
    public function used(string $id): JsonResponse
    {
        $response = CannedResponse::findOrFail($id);
        $response->increment('usage_count', 1, ['last_used_at' => now()]);

        return ApiResponse::success(['usage_count' => $response->usage_count]);
    }

    protected function storeRules(Request $request): array
    {
        return [
            'title' => ['required', 'string', 'max:100', Rule::unique('canned_responses')->where('business_id', Tenant::id())->ignore($request->route('id'))],
            'shortcut' => ['nullable', 'string', 'max:50', 'regex:/^[a-z0-9_\-]+$/i'],
            'body' => ['required', 'string', 'max:4096'],
            'trigger_keywords' => ['nullable', 'array', 'max:20'],
            'trigger_keywords.*' => ['string', 'max:100', 'regex:/\S/'],
            'match_type' => ['sometimes', Rule::in(['contains', 'exact', 'fuzzy'])],
            'auto_reply' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    protected function beforeSave(Request $request, Model $record, array $data): array
    {
        if (isset($data['shortcut'])) {
            $data['shortcut'] = strtolower(ltrim($data['shortcut'], '/'));
        }

        $keywords = array_key_exists('trigger_keywords', $data) ? $data['trigger_keywords'] : $record->trigger_keywords;
        if (($data['auto_reply'] ?? $record->auto_reply) && ! $keywords) {
            throw ValidationException::withMessages(['trigger_keywords' => 'Add at least one word that triggers the automatic reply.']);
        }

        return parent::beforeSave($request, $record, $data);
    }
}
