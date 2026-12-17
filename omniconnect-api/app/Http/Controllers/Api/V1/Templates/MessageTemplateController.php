<?php

namespace App\Http\Controllers\Api\V1\Templates;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\MessageTemplate;
use App\Models\TemplateCatalog;
use App\Services\WhatsApp\TemplateService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** /message-templates — WhatsApp message templates (local mirror of the WABA's templates). */
class MessageTemplateController extends Controller
{
    public function __construct(private TemplateService $templates) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'search' => 'nullable|string|max:100',
            'status' => 'nullable|string|max:128',
            'category' => 'nullable|string|max:128',
            'language' => 'nullable|string|max:10',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);
        $q = MessageTemplate::query();
        if ($search = trim((string) $request->query('search'))) {
            $q->where('name', 'like', "%{$search}%");
        }
        foreach (['status', 'category', 'language'] as $f) {
            if ($request->filled($f)) {
                $values = array_values(array_filter(array_map('trim', explode(',', (string) $request->query($f)))));
                $q->whereIn($f, $f === 'language' ? $values : array_map('strtoupper', $values));
            }
        }
        $sort = in_array($request->query('sort'), ['name', 'created_at', 'updated_at', 'status'], true) ? $request->query('sort') : 'updated_at';

        return ApiResponse::paginated($q->orderBy($sort, $request->query('order') === 'asc' ? 'asc' : 'desc')
            ->paginate(min(max((int) $request->query('per_page', 20), 1), 100)), 'OK', fn (MessageTemplate $t) => $this->templates->format($t));
    }

    public function names(Request $request): JsonResponse
    {
        $q = MessageTemplate::query()->orderBy('name');
        if ($request->boolean('approved_only', false)) {
            $q->where('status', 'APPROVED');
        }

        return ApiResponse::success($q->get(['id', 'name', 'language', 'category', 'status']));
    }

    public function show(string $id): JsonResponse
    {
        return ApiResponse::success($this->templates->format(MessageTemplate::findOrFail($id)));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:512', 'regex:/^[a-z0-9_]+$/'],
            'language' => 'required|string|max:10',
            'category' => ['required', Rule::in(TemplateService::CATEGORIES)],
            'components' => 'required|array|min:1|max:10',
            'parameter_format' => 'nullable|in:positional,named',
            'click_tracking_enabled' => 'nullable|boolean',
            'allow_category_change' => 'nullable|boolean',
            'submit' => 'nullable|boolean',
        ], ['name.regex' => 'Use lowercase letters, numbers and underscores only.']);
        [$template, $submitted] = $this->templates->create($this->business(), $data, $request->user());

        return ApiResponse::created($this->templates->format($template),
            $submitted ? 'Template submitted to WhatsApp for review' : 'Template saved as a draft (WhatsApp is not connected)');
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $t = MessageTemplate::findOrFail($id);
        $data = $request->validate([
            'category' => ['sometimes', Rule::in(TemplateService::CATEGORIES)],
            'components' => 'sometimes|array|min:1|max:10',
            'click_tracking_enabled' => 'sometimes|boolean',
            'submit' => 'sometimes|boolean',
            'allow_category_change' => 'sometimes|boolean',
        ]);
        $wasSubmitted = (bool) $t->meta_template_id;
        $t = $this->templates->update($this->business(), $t, $data);
        $message = ! $wasSubmitted && $t->meta_template_id ? 'Template submitted to WhatsApp for review' : 'Updated';

        return ApiResponse::success($this->templates->format($t->fresh()), $message);
    }

    public function destroy(string $id): JsonResponse
    {
        $this->templates->delete($this->business(), MessageTemplate::findOrFail($id));

        return ApiResponse::success(null, 'Deleted');
    }

    /** POST /message-templates/{id}/test-send — the approved template to one number, sample values where none are given. */
    public function testSend(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'phone' => 'required|string|max:32',
            'variables' => 'nullable|array',
            'variables.body' => 'nullable|array|max:50',
            'variables.body.*' => 'nullable|string|max:1024',
            'variables.header' => 'nullable|array|max:5',
            'variables.header.*' => 'nullable|string|max:2048',
            'variables.buttons' => 'nullable|array|max:10',
            'variables.buttons.*' => 'nullable|string|max:2000',
        ]);
        $result = $this->templates->testSend($this->business(), MessageTemplate::findOrFail($id), $data['phone'], array_filter($data['variables'] ?? []));

        return ApiResponse::success($result, 'Test message sent to '.$result['to']);
    }

    public function sync(): JsonResponse
    {
        $result = $this->templates->sync($this->business());

        return ApiResponse::success($result, "Synced {$result['synced']} templates");
    }

    public function import(Request $request): JsonResponse
    {
        $data = $request->validate([
            'catalog_template_id' => 'required|string|max:120',
            'name' => ['nullable', 'string', 'max:512', 'regex:/^[a-z0-9_]+$/'],
            'language' => 'nullable|string|max:10',
        ]);
        $entry = TemplateCatalog::where('id', $data['catalog_template_id'])->orWhere('slug', $data['catalog_template_id'])->firstOrFail();
        [$template, $submitted] = $this->templates->importFromCatalog($this->business(), $entry, $data['name'] ?? null, $data['language'] ?? null, $request->user());

        return ApiResponse::created($this->templates->format($template),
            $submitted ? 'Template imported and submitted for review' : 'Template imported as a draft (WhatsApp is not connected)');
    }

    private function business(): Business
    {
        return Business::findOrFail(Tenant::idOrFail());
    }
}
