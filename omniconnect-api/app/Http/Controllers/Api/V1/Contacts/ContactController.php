<?php

namespace App\Http\Controllers\Api\V1\Contacts;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Services\Contacts\ContactService;
use App\Services\Inbox\ConversationService;
use App\Services\Subscriptions\EntitlementService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** /contacts */
class ContactController extends Controller
{
    public function __construct(private ContactService $contacts) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => 'nullable|string|max:100',
            'tag' => 'nullable',
            'source' => 'nullable|string|max:100',
            'lifecycle_stage' => ['nullable', Rule::in(Contact::LIFECYCLE_STAGES)],
            'segment_id' => 'nullable|uuid',
            'allow_campaign' => 'nullable|in:true,false,1,0',
            'is_blocked' => 'nullable|in:true,false,1,0',
            'email_opted_out' => 'nullable|in:true,false,1,0',
            'created_from' => 'nullable|date',
            'created_to' => 'nullable|date',
            'sort' => 'nullable|in:name,created_at,updated_at,last_message_at',
            'order' => 'nullable|in:asc,desc',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);
        $mask = $this->mask($request);
        $q = $this->contacts->query($filters)->orderBy($filters['sort'] ?? 'created_at', $filters['order'] ?? 'desc');

        return ApiResponse::paginated($q->paginate((int) ($filters['per_page'] ?? 20)), 'OK', fn (Contact $c) => $this->contacts->format($c, $mask));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $contact = Contact::with('tags:tags.id,tags.name')->findOrFail($id);
        $data = $this->contacts->format($contact, $this->mask($request));
        $data['conversation_id'] = $contact->conversations()->whereNotNull('last_message_at')->orderByDesc('last_message_at')->value('id') ?? $contact->conversation()->value('id');

        return ApiResponse::success($data);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(true));
        // Plan cap on contacts (reference createContact; null = unlimited).
        app(EntitlementService::class)->enforceLimit(Tenant::idOrFail(), 'contacts_max', 1,
            "You've reached your plan's contact limit ({limit}). Upgrade to add more.");
        $contact = $this->contacts->create($data, $request->user());

        return ApiResponse::created($this->contacts->format($contact->load('tags:tags.id,tags.name')));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $contact = Contact::findOrFail($id);
        $data = $request->validate($this->rules(false));
        $contact = $this->contacts->update($contact, $data, $request->user());
        foreach ($contact->conversations()->get() as $conversation) {
            app(ConversationService::class)->broadcast($conversation);
        }

        return ApiResponse::success($this->contacts->format($contact->load('tags:tags.id,tags.name')), 'Updated');
    }

    public function destroy(string $id): JsonResponse
    {
        Contact::findOrFail($id)->delete();

        return ApiResponse::success(null, 'Deleted');
    }

    public function bulkDelete(Request $request): JsonResponse
    {
        $data = $request->validate(['ids' => 'required|array|min:1|max:5000', 'ids.*' => 'uuid']);
        $deleted = DB::transaction(fn () => Contact::whereIn('id', $data['ids'])->delete());

        return ApiResponse::success(['deleted' => $deleted], "{$deleted} contacts deleted");
    }

    public function validateImport(Request $request): JsonResponse
    {
        $data = $request->validate($this->importRules());

        return ApiResponse::success($this->contacts->validateImport($data['contacts'] ?? $data['rows'], $data['default_region'] ?? null));
    }

    public function import(Request $request): JsonResponse
    {
        $data = $request->validate($this->importRules() + [
            'tags' => 'nullable|array',
            'tags.*' => 'string|max:100',
            'update_existing' => 'nullable|boolean',
            'source' => 'nullable|string|max:100',
        ]);
        // Plan cap on contacts (reference importContacts): only rows that create a NEW contact count;
        // re-importing existing ones updates in place and is never blocked.
        $rows = $data['contacts'] ?? $data['rows'];
        $entitlements = app(EntitlementService::class);
        $gate = $entitlements->checkLimit(Tenant::idOrFail(), 'contacts_max', 0);
        if (! $gate['allowed'] || $gate['limit'] !== null) { // skip the row analysis when unlimited
            $willImport = (int) $this->contacts->validateImport($rows, $data['default_region'] ?? null)['new'];
            $entitlements->enforceLimit(Tenant::idOrFail(), 'contacts_max', $willImport,
                "Importing {$willImport} new contacts would exceed your plan's contact limit ({limit}). You currently have {used}. Upgrade to add more.");
        }
        $result = DB::transaction(fn () => $this->contacts->import(
            $data['contacts'] ?? $data['rows'],
            $data['tags'] ?? [],
            (bool) ($data['update_existing'] ?? false),
            $data['default_region'] ?? null,
            $request->user(),
            $data['source'] ?? null,
        ));

        return ApiResponse::success($result, "Imported: {$result['created']} created, {$result['updated']} updated, {$result['skipped']} skipped");
    }

    public function export(Request $request): Response
    {
        $data = $request->validate([
            'ids' => 'nullable|array|max:100000',
            'ids.*' => 'uuid',
            'filters' => 'nullable|array',
        ]);
        $filters = (array) ($data['filters'] ?? []);
        if (! empty($data['ids'])) {
            $filters['ids'] = $data['ids'];
        }
        $csv = $this->contacts->exportCsv($this->contacts->query($filters), $this->mask($request));

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="contacts-'.now()->format('Ymd-His').'.csv"',
        ]);
    }

    private function rules(bool $create): array
    {
        $req = $create ? 'required' : 'sometimes';

        return [
            'name' => [$create ? 'nullable' : 'sometimes', 'nullable', 'string', 'max:255'],
            'country_code' => ['nullable', 'string', 'max:6'],
            'contact_no' => [$create ? 'required_without:phone' : 'sometimes', 'nullable', 'string', 'max:32'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'source' => ['sometimes', 'nullable', 'string', 'max:100'],
            'company' => ['sometimes', 'nullable', 'string', 'max:255'],
            'lifecycle_stage' => ['sometimes', 'required', Rule::in(Contact::LIFECYCLE_STAGES)],
            'is_muted' => ['sometimes', 'boolean'],
            'allow_campaign' => ['sometimes', 'boolean'],
            'email_opted_out' => ['sometimes', 'boolean'],
            'confirm_number_change' => ['sometimes', 'boolean'],
            'tags' => ['sometimes', 'array', 'max:50'],
            'tags.*' => ['string', 'max:100'],
            'attributes' => ['sometimes', 'nullable', 'array', 'max:50'],
            'default_region' => ['sometimes', 'nullable', 'string', 'size:2'],
        ];
    }

    private function importRules(): array
    {
        return [
            'contacts' => 'required_without:rows|array|max:'.ContactService::IMPORT_MAX_ROWS,
            'rows' => 'required_without:contacts|array|max:'.ContactService::IMPORT_MAX_ROWS,
            'default_region' => 'nullable|string|size:2',
        ];
    }

    private function mask(Request $request): bool
    {
        return app(ConversationService::class)->shouldMaskPhones($request->user());
    }
}
