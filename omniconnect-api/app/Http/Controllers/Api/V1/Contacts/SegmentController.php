<?php

namespace App\Http\Controllers\Api\V1\Contacts;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\Segment;
use App\Models\SegmentFeedback;
use App\Services\Contacts\ContactService;
use App\Services\Contacts\SegmentService;
use App\Services\Inbox\ConversationService;
use App\Services\Subscriptions\EntitlementService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** /segments — dynamic (filter) and static (fixed list) audiences. */
class SegmentController extends Controller
{
    public function __construct(private SegmentService $segments, private ContactService $contacts) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate(['search' => 'nullable|string|max:100', 'type' => 'nullable|in:dynamic,static', 'per_page' => 'nullable|integer|min:1|max:100']);
        $q = Segment::query();
        if ($search = trim((string) $request->query('search'))) {
            $q->where('name', 'like', "%{$search}%");
        }
        if ($type = $request->query('type')) {
            $q->where('type', $type);
        }
        $q->orderBy(in_array($request->query('sort'), ['name', 'created_at', 'contacts_count'], true) ? $request->query('sort') : 'created_at',
            $request->query('order') === 'asc' ? 'asc' : 'desc');

        return ApiResponse::paginated($q->paginate(min(max((int) $request->query('per_page', 20), 1), 100)), 'OK', fn (Segment $s) => $this->format($s));
    }

    public function show(string $id): JsonResponse
    {
        $segment = $this->segments->refreshCount(Segment::findOrFail($id));

        return ApiResponse::success($this->format($segment));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(true));
        [$match, $filters] = $this->segments->normaliseRules($data['rules'] ?? $data['filters'] ?? [], $data['match'] ?? null);
        $type = $data['type'] ?? (empty($filters) && ! empty($data['contact_ids']) ? 'static' : 'dynamic');

        // Plan gates (reference createSegment): dynamic segments are a feature, and segments are count-capped.
        $entitlements = app(EntitlementService::class);
        if ($type === 'dynamic') {
            $entitlements->enforceFeature(Tenant::idOrFail(), 'dynamic_segments',
                "Dynamic (auto-updating) segments aren't on your plan. Create a static segment or upgrade.");
        }
        $entitlements->enforceLimit(Tenant::idOrFail(), 'segments_max', 1,
            "You've reached your plan's segment limit ({limit}). Upgrade to add more.");

        $segment = DB::transaction(function () use ($data, $match, $filters, $type, $request) {
            $segment = Segment::create([
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'type' => $type,
                'match' => $match,
                'filters' => $type === 'dynamic' ? $filters : null,
                'created_by' => $request->user()->id,
            ]);
            $this->syncMembers($segment, $data['contact_ids'] ?? [], $data['excluded_contact_ids'] ?? []);

            return $this->segments->refreshCount($segment);
        });

        return ApiResponse::created($this->format($segment));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $segment = Segment::findOrFail($id);
        $data = $request->validate($this->rules(false, $segment->id));
        DB::transaction(function () use ($segment, $data) {
            $updates = array_intersect_key($data, array_flip(['name', 'description']));
            if (array_key_exists('rules', $data) || array_key_exists('filters', $data) || array_key_exists('match', $data)) {
                [$match, $filters] = $this->segments->normaliseRules($data['rules'] ?? $data['filters'] ?? $segment->filters ?? [], $data['match'] ?? $segment->match);
                $updates += ['match' => $match, 'filters' => $segment->type === 'dynamic' ? $filters : null];
            }
            $segment->update($updates);
            if (array_key_exists('contact_ids', $data) || array_key_exists('excluded_contact_ids', $data)) {
                $this->syncMembers($segment, $data['contact_ids'] ?? null, $data['excluded_contact_ids'] ?? null, $data['member_mode'] ?? 'add');
            }
            $this->segments->refreshCount($segment);
        });

        return ApiResponse::success($this->format($segment->fresh()), 'Updated');
    }

    public function destroy(string $id): JsonResponse
    {
        Segment::findOrFail($id)->delete();

        return ApiResponse::success(null, 'Deleted');
    }

    public function contacts(Request $request, string $id): JsonResponse
    {
        $request->validate(['search' => 'nullable|string|max:100', 'per_page' => 'nullable|integer|min:1|max:100']);
        $segment = Segment::findOrFail($id);
        $q = $this->segments->applySegment($this->contacts->query(['search' => $request->query('search')]), $segment);
        $mask = app(ConversationService::class)->shouldMaskPhones($request->user());

        return ApiResponse::paginated($q->orderByDesc('contacts.created_at')->paginate(min(max((int) $request->query('per_page', 20), 1), 100)), 'OK',
            fn (Contact $c) => $this->contacts->format($c, $mask));
    }

    /** Removes a contact from the segment: deletes a static member, or excludes it from a dynamic one. */
    public function removeContact(string $id, string $contactId): JsonResponse
    {
        $segment = Segment::findOrFail($id);
        $contact = Contact::findOrFail($contactId);
        if ($segment->type === 'static') {
            $segment->contacts()->detach($contact->id);
        } else {
            $segment->contacts()->syncWithoutDetaching([$contact->id => ['excluded' => true]]);
        }
        $this->segments->refreshCount($segment);

        return ApiResponse::success($this->format($segment), 'Contact removed from segment');
    }

    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'rules' => 'nullable',
            'filters' => 'nullable|array',
            'match' => 'nullable|in:all,any,and,or',
            'limit' => 'nullable|integer|min:1|max:50',
        ]);
        [$match, $filters] = $this->segments->normaliseRules($data['rules'] ?? $data['filters'] ?? [], $data['match'] ?? null);
        $result = $this->segments->preview($match, $filters, (int) ($data['limit'] ?? 10));
        $mask = app(ConversationService::class)->shouldMaskPhones($request->user());
        $sample = $result['sample']->map(fn (Contact $c) => $this->contacts->format($c, $mask))->values();

        return ApiResponse::success(['count' => $result['count'], 'sample' => $sample, 'contacts' => $sample, 'match' => $match, 'filters' => $filters]);
    }

    public function feedback(Request $request): JsonResponse
    {
        $data = $request->validate(['message' => 'required_without:feedback|nullable|string|max:5000', 'feedback' => 'nullable|string|max:5000', 'context' => 'nullable|array']);
        $row = SegmentFeedback::create([
            'user_id' => $request->user()->id,
            'message' => $data['message'] ?? $data['feedback'],
            'context' => $data['context'] ?? null,
        ]);

        return ApiResponse::created(['id' => $row->id], 'Thanks for the feedback');
    }

    private function format(Segment $s): array
    {
        return [
            'id' => $s->id,
            'name' => $s->name,
            'description' => $s->description,
            'type' => $s->type,
            'match' => $s->match,
            'filters' => $s->filters ?? [],
            'rules' => ['match' => $s->match, 'filters' => $s->filters ?? []],
            'contacts_count' => (int) $s->contacts_count,
            'created_by' => $s->created_by,
            'created_at' => $s->created_at?->toIso8601String(),
            'updated_at' => $s->updated_at?->toIso8601String(),
        ];
    }

    private function rules(bool $create, ?string $ignore = null): array
    {
        $s = $create ? 'required' : 'sometimes';

        return [
            'name' => [$s, 'string', 'max:255', Rule::unique('segments')->where('business_id', Tenant::id())->ignore($ignore)],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'type' => [$create ? 'sometimes' : 'prohibited', 'in:dynamic,static'],
            'match' => ['sometimes', 'nullable', 'in:all,any,and,or'],
            'rules' => ['sometimes', 'nullable'],
            'filters' => ['sometimes', 'nullable', 'array', 'max:50'],
            'contact_ids' => ['sometimes', 'nullable', 'array', 'max:100000'],
            'contact_ids.*' => ['uuid'],
            'excluded_contact_ids' => ['sometimes', 'nullable', 'array'],
            'excluded_contact_ids.*' => ['uuid'],
            'member_mode' => ['sometimes', 'in:add,replace'],
        ];
    }

    private function syncMembers(Segment $segment, ?array $include, ?array $exclude, string $mode = 'add'): void
    {
        if ($include !== null) {
            $ids = Contact::whereIn('id', $include)->pluck('id')->all();
            if ($mode === 'replace') {
                DB::table('segment_contacts')->where('segment_id', $segment->id)->where('excluded', false)->delete();
            }
            foreach (array_chunk($ids, 1000) as $chunk) {
                $segment->contacts()->syncWithoutDetaching(array_fill_keys($chunk, ['excluded' => false]));
            }
        }
        if ($exclude !== null) {
            $ids = Contact::whereIn('id', $exclude)->pluck('id')->all();
            foreach (array_chunk($ids, 1000) as $chunk) {
                $segment->contacts()->syncWithoutDetaching(array_fill_keys($chunk, ['excluded' => true]));
            }
        }
    }
}
