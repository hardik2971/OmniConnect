<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\WhatsAppException;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\WhatsappFlow;
use App\Models\WhatsappFlowField;
use App\Models\WhatsappFlowSubmission;
use App\Services\Analytics\AnalyticsSupport;
use App\Services\Inbox\ConversationService;
use App\Services\Subscriptions\EntitlementService;
use App\Services\WhatsAppFlows\FlowJsonBuilder;
use App\Services\WhatsAppFlows\FlowSendService;
use App\Services\WhatsAppFlows\WhatsAppFlowService;
use App\Support\ApiResponse;
use App\Support\Phone;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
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
        $q = WhatsappFlow::query()->with('screens.fields')->withCount(['submissions' => fn ($s) => $s->where('is_test', false)]);
        if ($search = trim((string) $request->query('search'))) {
            $q->where(fn ($w) => $w->where('name', 'like', "%{$search}%")->orWhere('category', 'like', "%{$search}%")->orWhere('meta_flow_id', 'like', "%{$search}%"));
        }
        if ($request->filled('status')) {
            $q->whereIn('status', array_map(fn ($s) => strtolower(trim($s)), explode(',', (string) $request->query('status'))));
        }
        $sort = in_array($request->query('sort'), ['name', 'created_at', 'updated_at', 'status'], true) ? $request->query('sort') : 'updated_at';

        return ApiResponse::paginated(
            $q->orderBy($sort, $request->query('order') === 'asc' ? 'asc' : 'desc')
                ->paginate(min(max((int) $request->query('per_page', 20), 1), 100)),
            'Flows retrieved successfully',
            fn (WhatsappFlow $f) => $this->flows->format($f) + ['submissions_count' => (int) $f->submissions_count],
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
        $this->assertReady(null, $data);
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
        if ($flow->status === WhatsappFlow::DRAFT) {
            $this->assertReady($flow, $data);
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

    /** Answers customers sent, newest first. */
    public function submissions(Request $request, string $id): JsonResponse
    {
        $flow = WhatsappFlow::findOrFail($id);
        $f = $this->submissionFilters($request);
        $mask = $this->maskPhones($request);

        return ApiResponse::paginated($this->submissionQuery($flow, $f)->paginate((int) ($f['per_page'] ?? 20)), 'OK',
            fn (WhatsappFlowSubmission $s) => $this->formatSubmission($s, $mask));
    }

    public function exportSubmissions(Request $request, string $id): Response
    {
        $flow = WhatsappFlow::findOrFail($id);
        $mask = $this->maskPhones($request);
        $rows = $this->submissionQuery($flow, $this->submissionFilters($request))->limit(10000)->get()
            ->map(fn (WhatsappFlowSubmission $s) => $this->formatSubmission($s, $mask));
        $questions = $rows->flatMap(fn ($r) => array_keys((array) $r['answers']))->unique()->values();
        $headers = [['key' => 'contact_name', 'label' => 'Name'], ['key' => 'contact_phone', 'label' => 'Phone'], ['key' => 'submitted_at', 'label' => 'Sent'],
            ...$questions->map(fn ($q) => ['key' => 'q:'.$q, 'label' => (string) $q])->all()];
        $flat = $rows->map(fn ($r) => $r + collect((array) $r['answers'])->mapWithKeys(fn ($v, $k) => ['q:'.$k => is_array($v) ? implode(', ', array_filter($v, 'is_scalar')) : $v])->all());

        return response(AnalyticsSupport::toCsv($headers, $flat), 200, [
            'Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="form-answers.csv"',
        ]);
    }

    /** Sends the form to a number that wrote in the last 24 hours (WhatsApp allows no one else). */
    public function test(Request $request, string $id, FlowSendService $sender): JsonResponse
    {
        $flow = $this->publishedOrFail($id);
        $data = $request->validate(['phone' => 'required|string|max:32', 'body' => 'required|string|max:1024', 'button_text' => 'nullable|string|max:30', 'footer' => 'nullable|string|max:60']);
        $waId = Phone::digits($data['phone']);
        $conversation = $waId === '' ? null : Conversation::with('contact')->whereHas('contact', fn ($c) => $c->where('wa_id', $waId))->first();
        if (! $conversation || ! $conversation->isWindowOpen()) {
            throw ValidationException::withMessages(['phone' => 'This number must send your WhatsApp number a message first. WhatsApp allows a test for 24 hours after that.']);
        }
        $message = $sender->send($conversation, $flow, $data, $request->user(), test: true);
        if ($message->status === 'failed') {
            return ApiResponse::error($message->error_message ?: 'WhatsApp rejected the message.', 422);
        }

        return ApiResponse::success(['conversation_id' => $conversation->id], 'Test form sent');
    }

    public function duplicate(Request $request, string $id): JsonResponse
    {
        $source = WhatsappFlow::findOrFail($id);
        $flow = $this->flows->format($source);
        $base = mb_substr($flow['name'], 0, 240).' (copy';
        for ($n = 1, $name = $base.')'; $this->flows->nameExists($name); $name = $base.' '.(++$n).')');
        ['flow' => $copy] = $this->flows->create($this->business(), $request->user(), [
            'name' => $name, 'description' => $flow['description'], 'category' => $flow['category'], 'categories' => $flow['categories'],
        ] + ($flow['custom_json'] ? ['json' => $source->flow_json] : ['screens' => $flow['screens']]));

        return ApiResponse::created($this->flows->format($copy->fresh()), 'Copied as a draft');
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

    private function submissionFilters(Request $request): array
    {
        return $request->validate([
            'search' => 'nullable|string|max:100', 'include_test' => 'nullable|in:0,1,true,false',
            'per_page' => 'nullable|integer|min:1|max:100', 'page' => 'nullable|integer|min:1',
        ]);
    }

    private function submissionQuery(WhatsappFlow $flow, array $f): HasMany
    {
        return $flow->submissions()->with('contact:id,name,wa_id')
            ->when(! filter_var($f['include_test'] ?? false, FILTER_VALIDATE_BOOLEAN), fn ($q) => $q->where('is_test', false))
            ->when(trim((string) ($f['search'] ?? '')), fn ($q, $s) => $q->whereHas('contact', fn ($c) => $c->where(fn ($w) => $w
                ->where('name', 'like', '%'.addcslashes($s, '%_\\').'%')
                ->when(Phone::digits($s) !== '', fn ($w) => $w->orWhere('wa_id', 'like', '%'.Phone::digits($s).'%')))))
            ->orderByDesc('submitted_at')->orderByDesc('id');
    }

    private function formatSubmission(WhatsappFlowSubmission $s, bool $mask): array
    {
        $phone = $s->contact?->plusNumber();

        return [
            'id' => $s->id, 'contact_id' => $s->contact_id, 'contact_name' => $s->contact?->name, 'contact_phone' => $mask ? Phone::mask($phone) : $phone,
            'conversation_id' => $s->conversation_id, 'answers' => (object) ($s->answers ?? []), 'is_test' => $s->is_test, 'submitted_at' => $s->submitted_at?->toISOString(),
        ];
    }

    private function maskPhones(Request $request): bool
    {
        return app(ConversationService::class)->shouldMaskPhones($request->user());
    }

    private function publishedOrFail(string $id): WhatsappFlow
    {
        $flow = WhatsappFlow::findOrFail($id);
        if ($flow->status !== WhatsappFlow::PUBLISHED || ! $flow->meta_flow_id) {
            throw ValidationException::withMessages(['flow' => 'Publish this form to WhatsApp before sending it.']);
        }

        return $flow;
    }

    private function validated(Request $request, bool $creating): array
    {
        $request->replace($this->normalize($request->all()));
        $sometimes = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'name' => [$sometimes, 'string', 'max:255', 'regex:/\S/'],
            'description' => 'sometimes|nullable|string|max:500',
            'category' => [$creating ? 'required_without:categories' : 'sometimes', 'nullable', 'string', 'max:100'],
            'categories' => [$creating ? 'required_without:category' : 'sometimes', 'nullable', 'array', 'min:1', 'max:8'],
            'categories.*' => ['string', Rule::in(FlowJsonBuilder::META_CATEGORIES)],
            // Clients may only set draft/published — deprecated is mirrored from Meta by the sync.
            'status' => ['sometimes', 'nullable', Rule::in([WhatsappFlow::DRAFT, WhatsappFlow::PUBLISHED])],
            'json' => 'sometimes|array',
            'json.screens' => 'required_with:json|array|min:1',
            'screens' => 'sometimes|array|min:1|max:50',
            'screens.*.title' => 'nullable|string|max:255',
            'screens.*.subtitle' => 'nullable|string|max:255',
            'screens.*.button_label' => 'nullable|string|max:255',
            'screens.*.fields' => 'present|array|max:50',
            'screens.*.fields.*.type' => ['required', Rule::in(WhatsappFlowField::TYPES)],
            'screens.*.fields.*.label' => 'nullable|string|max:255',
            'screens.*.fields.*.required' => 'nullable|boolean',
            'screens.*.fields.*.supporting_text' => 'nullable|string|max:255',
            'screens.*.fields.*.options' => 'nullable|array|max:50',
            'screens.*.fields.*.options.*' => 'nullable|string|max:255',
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

    /** A form can be saved half-finished, but not sent to WhatsApp that way. */
    private function assertReady(?WhatsappFlow $flow, array $data): void
    {
        if (($data['status'] ?? null) === WhatsappFlow::PUBLISHED && ($problems = $this->flows->problems($flow, $data))) {
            throw ValidationException::withMessages(['screens' => $problems]);
        }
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
