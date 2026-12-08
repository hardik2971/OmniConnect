<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\WhatsAppException;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\WhatsappFlow;
use App\Models\WhatsappFlowField;
use App\Services\Subscriptions\EntitlementService;
use App\Services\WhatsAppFlows\FlowJsonBuilder;
use App\Services\WhatsAppFlows\WhatsAppFlowService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * /whatsapp-flows — WhatsApp Flows (Meta in-chat forms): builder CRUD, publish to Meta, sync from Meta,
 * and the published list used by the chatbot "WhatsApp Flow" node. Drafts are free to build; publishing
 * (status → published) is gated by the plan's `whatsapp_flows` feature.
 */
class WhatsAppFlowController extends Controller
{
    public function __construct(private WhatsAppFlowService $flows, private EntitlementService $entitlements) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'search' => 'nullable|string|max:100',
            'status' => 'nullable|string|max:64',
            'per_page' => 'nullable|integer|min:1|max:100',
            'page' => 'nullable|integer|min:1',
        ]);
        $q = WhatsappFlow::query()->with('screens.fields');
        if ($search = trim((string) $request->query('search'))) {
            $q->where('name', 'like', "%{$search}%");
        }
        if ($request->filled('status')) {
            $q->whereIn('status', array_map(fn ($s) => strtolower(trim($s)), explode(',', (string) $request->query('status'))));
        }
        $sort = in_array($request->query('sort'), ['name', 'created_at', 'updated_at', 'status'], true) ? $request->query('sort') : 'updated_at';

        return ApiResponse::paginated(
            $q->orderBy($sort, $request->query('order') === 'asc' ? 'asc' : 'desc')
                ->paginate(min(max((int) $request->query('per_page', 20), 1), 100)),
            'Flows retrieved successfully',
            fn (WhatsappFlow $f) => $this->flows->format($f),
        );
    }

    public function published(): JsonResponse
    {
        return ApiResponse::success($this->flows->published(), 'Published flows retrieved successfully');
    }

    public function show(string $id): JsonResponse
    {
        return ApiResponse::success($this->flows->format(WhatsappFlow::findOrFail($id)), 'Flow retrieved successfully');
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, creating: true);
        if ($denied = $this->assertCanPublish($data)) {
            return $denied;
        }
        $this->assertUniqueName($data['name']);

        ['flow' => $flow, 'error' => $error] = $this->flows->create($this->business(), $request->user(), $data);
        if ($error) {
            return $this->publishFailed($error, $flow->fresh());
        }

        return ApiResponse::created($this->flows->format($flow->fresh()), 'Flow created successfully');
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $flow = WhatsappFlow::findOrFail($id);
        $data = $this->validated($request, creating: false);
        if ($denied = $this->assertCanPublish($data)) {
            return $denied;
        }
        if (isset($data['name'])) {
            $this->assertUniqueName($data['name'], $flow->id);
        }

        $result = $this->flows->update($this->business(), $flow, $data);
        if (($result['reason'] ?? null) === 'locked') {
            return ApiResponse::error("Published or deprecated flows can't be edited.", 409);
        }
        if ($result['error']) {
            return $this->publishFailed($result['error'], $result['flow']->fresh(), draftSaved: false);
        }

        return ApiResponse::success($this->flows->format($result['flow']->fresh()),
            ($data['status'] ?? null) === WhatsappFlow::PUBLISHED ? 'Flow published' : 'Flow updated successfully');
    }

    public function sync(Request $request): JsonResponse
    {
        $result = $this->flows->sync($this->business(), $request->user());

        return ApiResponse::success($result, "Synced {$result['synced']} flows");
    }

    public function destroy(string $id): JsonResponse
    {
        $result = $this->flows->delete($this->business(), WhatsappFlow::findOrFail($id));
        if (! $result['ok']) {
            return ApiResponse::error($result['message'], 400);
        }

        return ApiResponse::success(null, 'Flow deleted successfully');
    }

    // ─── Helpers ───────────────────────────────────────────────────────────────

    private function validated(Request $request, bool $creating): array
    {
        $request->replace($this->normalize($request->all()));
        $sometimes = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'name' => [$sometimes, 'string', 'max:255', 'regex:/\S/'],
            'category' => [$creating ? 'required_without:categories' : 'sometimes', 'nullable', 'string', 'max:100'],
            'categories' => [$creating ? 'required_without:category' : 'sometimes', 'nullable', 'array', 'min:1', 'max:8'],
            'categories.*' => ['string', Rule::in(FlowJsonBuilder::META_CATEGORIES)],
            // Clients may only set draft/published — deprecated is mirrored from Meta by the sync.
            'status' => ['sometimes', 'nullable', Rule::in([WhatsappFlow::DRAFT, WhatsappFlow::PUBLISHED])],
            'json' => 'sometimes|array',
            'json.screens' => 'required_with:json|array|min:1',
            'screens' => 'sometimes|array|min:1|max:50',
            'screens.*.title' => 'nullable|string|max:255',
            'screens.*.button_label' => 'nullable|string|max:255',
            'screens.*.fields' => 'present|array|max:50',
            'screens.*.fields.*.type' => ['required', Rule::in(WhatsappFlowField::TYPES)],
            'screens.*.fields.*.label' => 'nullable|string|max:255',
            'screens.*.fields.*.required' => 'nullable|boolean',
            'screens.*.fields.*.supporting_text' => 'nullable|string|max:255',
            'screens.*.fields.*.options' => 'nullable|array|max:50',
            'screens.*.fields.*.options.*' => 'string|max:255',
        ], ['name.regex' => 'The name cannot be blank.']);
    }

    /** Accepts the reference builder's camelCase keys (buttonLabel, supportingText) and any status casing. */
    private function normalize(array $input): array
    {
        if (isset($input['status']) && is_string($input['status'])) {
            $input['status'] = strtolower($input['status']);
        }
        if (isset($input['categories']) && is_array($input['categories'])) {
            $input['categories'] = array_map(fn ($c) => is_string($c) ? strtoupper($c) : $c, $input['categories']);
        }
        if (isset($input['screens']) && is_array($input['screens'])) {
            foreach ($input['screens'] as $i => $screen) {
                if (! is_array($screen)) {
                    continue;
                }
                if (array_key_exists('buttonLabel', $screen) && ! array_key_exists('button_label', $screen)) {
                    $screen['button_label'] = $screen['buttonLabel'];
                }
                unset($screen['buttonLabel'], $screen['id']);
                $screen['fields'] ??= [];
                if (is_array($screen['fields'])) {
                    foreach ($screen['fields'] as $j => $field) {
                        if (is_array($field)) {
                            if (array_key_exists('supportingText', $field) && ! array_key_exists('supporting_text', $field)) {
                                $field['supporting_text'] = $field['supportingText'];
                            }
                            unset($field['supportingText'], $field['id']);
                            $screen['fields'][$j] = $field;
                        }
                    }
                }
                $input['screens'][$i] = $screen;
            }
        }

        return $input;
    }

    /** Publishing a flow (go-live) is a paid feature; building and saving drafts is free. */
    private function assertCanPublish(array $data): ?JsonResponse
    {
        if (($data['status'] ?? null) !== WhatsappFlow::PUBLISHED) {
            return null;
        }
        $features = $this->entitlements->resolve(Tenant::idOrFail())['features'] ?? [];
        if (empty($features['whatsapp_flows'])) {
            return ApiResponse::error('Publishing WhatsApp Flows requires an upgrade to Pro or Enterprise.', 403,
                ['data' => ['code' => 'PLAN_UPGRADE_REQUIRED', 'feature' => 'whatsapp_flows']]);
        }

        return null;
    }

    private function assertUniqueName(string $name, ?string $exceptId = null): void
    {
        if ($this->flows->nameExists($name, $exceptId)) {
            throw ValidationException::withMessages(['name' => 'A flow with this name already exists.']);
        }
    }

    /** The flow is kept as an editable draft; surface Meta's reason (409 when WhatsApp isn't connected). */
    private function publishFailed(WhatsAppException $e, WhatsappFlow $flow, bool $draftSaved = true): JsonResponse
    {
        $message = ($draftSaved ? 'The flow was saved as a draft, but publishing to WhatsApp failed: ' : 'Publishing to WhatsApp failed: ').$e->getMessage();

        return ApiResponse::error($message, $e->status, ['meta_code' => $e->metaCode, 'data' => $this->flows->format($flow)]);
    }

    private function business(): Business
    {
        return Business::findOrFail(Tenant::idOrFail());
    }
}
