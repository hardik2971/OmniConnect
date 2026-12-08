<?php

namespace App\Http\Controllers\Api\V1\PublicApi;

use App\Jobs\Connectors\SyncHubspotContact;
use App\Models\Contact;
use App\Models\HubspotContactLink;
use App\Services\Connectors\DomainEvents;
use App\Services\Connectors\HubspotService;
use App\Services\Connectors\PhoneNumber;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** /public/contacts — scopes contacts:read / contacts:write. */
class PublicContactController extends PublicApiController
{
    public static function sanitize(Contact $c): array
    {
        return [
            'id' => $c->id,
            'name' => $c->name,
            'phone' => $c->wa_id,
            'country_code' => $c->country_code,
            'contact_no' => $c->phone,
            'email' => $c->email,
            'source' => $c->source,
            'campaign_opt_in' => (bool) $c->allow_campaign,
            'is_blocked' => (bool) $c->is_blocked,
            'attributes' => (object) ($c->getAttribute('attributes') ?? []),
            'created_at' => $c->created_at,
            'updated_at' => $c->updated_at,
        ];
    }

    private static function attributeRules(): array
    {
        return [
            'attributes' => ['nullable', 'array'],
            'attributes.*' => ['nullable', 'max:1000'],
        ];
    }

    private static function normaliseAttributes(?array $attributes): ?array
    {
        if ($attributes === null) {
            return null;
        }
        $out = [];
        foreach ($attributes as $k => $v) {
            $out[mb_substr((string) $k, 0, 100)] = $v === null ? '' : (is_scalar($v) ? (string) $v : json_encode($v));
        }

        return $out;
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'campaign_opt_in' => ['nullable', 'in:true,false,1,0'],
            'created_from' => ['nullable', 'date'], 'created_to' => ['nullable', 'date'],
        ]);
        $q = Contact::query();
        if ($search = trim((string) $request->query('search', ''))) {
            $q->where(fn ($w) => $w->where('name', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%")
                ->orWhere('wa_id', 'like', '%'.PhoneNumber::digits($search).'%')->orWhere('email', 'like', "%{$search}%"));
        }
        if ($request->filled('source')) {
            $q->where('source', $request->query('source'));
        }
        if (($optIn = self::boolParam($request->query('campaign_opt_in'))) !== null) {
            $q->where('allow_campaign', $optIn);
        }
        if ($request->filled('created_from')) {
            $q->where('created_at', '>=', Carbon::parse($request->query('created_from')));
        }
        if ($request->filled('created_to')) {
            $q->where('created_at', '<=', Carbon::parse($request->query('created_to')));
        }

        return ApiResponse::paginated($q->orderByDesc('created_at')->paginate($this->perPage($request)),
            'Contacts fetched successfully.', fn (Contact $c) => self::sanitize($c));
    }

    public function show(string $id): JsonResponse
    {
        $contact = Contact::query()->find($id);

        return $contact ? ApiResponse::success(self::sanitize($contact), 'Contact fetched successfully.')
            : ApiResponse::error('Contact not found.', 404);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:32'],
            'country_code' => ['nullable', 'string', 'max:6'],
            'name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'source' => ['nullable', 'string', 'max:100'],
            'campaign_opt_in' => ['nullable', 'boolean'],
        ] + self::attributeRules());

        $resolved = PhoneNumber::resolve($data['phone'], $data['country_code'] ?? null);
        if (! $resolved) {
            return ApiResponse::error('phone is not a valid number. Include the country code, e.g. "+919876543210".', 400);
        }
        if (Contact::query()->where('wa_id', $resolved['wa_id'])->exists()) {
            return ApiResponse::error('Contact with this number already exists.', 409);
        }

        try {
            $contact = Contact::create([
                'name' => trim((string) ($data['name'] ?? '')) ?: 'Unknown',
                'country_code' => $resolved['country_code'],
                'phone' => $resolved['phone'],
                'wa_id' => $resolved['wa_id'],
                'email' => $data['email'] ?? null,
                // Without a source, label the calling integration so API contacts are distinguishable.
                'source' => $data['source'] ?? mb_substr('API: '.$this->token($request)->name, 0, 100),
                'allow_campaign' => $data['campaign_opt_in'] ?? true,
                'attributes' => self::normaliseAttributes($data['attributes'] ?? null),
                'created_by' => $this->token($request)->created_by,
            ]);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            return ApiResponse::error('Contact with this number already exists.', 409);
        }

        DomainEvents::contactCreated($contact);

        return ApiResponse::created(self::sanitize($contact->fresh()), 'Contact created successfully.');
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $contact = Contact::query()->find($id);
        if (! $contact) {
            return ApiResponse::error('Contact not found.', 404);
        }
        $data = $request->validate([
            'phone' => ['sometimes', 'string', 'max:32'],
            'country_code' => ['sometimes', 'string', 'max:6'],
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'source' => ['sometimes', 'nullable', 'string', 'max:100'],
            'campaign_opt_in' => ['sometimes', 'boolean'],
        ] + self::attributeRules());

        $patch = [];
        if (isset($data['name']) && trim($data['name']) !== '') {
            $patch['name'] = trim($data['name']);
        }
        if (array_key_exists('phone', $data) || array_key_exists('country_code', $data)) {
            $resolved = array_key_exists('phone', $data)
                ? PhoneNumber::resolve($data['phone'], $data['country_code'] ?? $contact->country_code)
                : PhoneNumber::resolve('+'.PhoneNumber::digits($data['country_code']).$contact->phone);
            if (! $resolved) {
                return ApiResponse::error(array_key_exists('phone', $data)
                    ? 'phone is not a valid number. Include the country code, e.g. "+919876543210".'
                    : 'country_code does not give a valid number for this contact\'s existing number. Send phone as well.', 400);
            }
            if (Contact::query()->where('wa_id', $resolved['wa_id'])->whereKeyNot($contact->id)->exists()) {
                return ApiResponse::error('Contact with this number already exists.', 409);
            }
            $patch += ['country_code' => $resolved['country_code'], 'phone' => $resolved['phone'], 'wa_id' => $resolved['wa_id']];
        }
        foreach (['email' => 'email', 'source' => 'source', 'campaign_opt_in' => 'allow_campaign'] as $in => $col) {
            if (array_key_exists($in, $data)) {
                $patch[$col] = $data[$in];
            }
        }
        if (array_key_exists('attributes', $data)) {
            $patch['attributes'] = self::normaliseAttributes($data['attributes']);
        }
        $contact->update($patch);

        if (app(HubspotService::class)->isConnected($contact->business_id)) {
            SyncHubspotContact::dispatch($contact->business_id, $contact->id);
        }

        return ApiResponse::success(self::sanitize($contact->fresh()), 'Contact updated successfully.');
    }

    /** Deletes the contact (its conversations and messages go with it) and archives its HubSpot twin. */
    public function destroy(string $id): JsonResponse
    {
        $contact = Contact::query()->find($id);
        if (! $contact) {
            return ApiResponse::error('Contact not found.', 404);
        }
        $snapshot = self::sanitize($contact);
        $hubspotId = HubspotContactLink::query()->where('contact_id', $contact->id)->value('hubspot_contact_id');
        $contact->delete();
        if ($hubspotId) {
            SyncHubspotContact::dispatch($contact->business_id, null, $hubspotId);
        }

        return ApiResponse::success($snapshot, 'Contact deleted successfully.');
    }
}
