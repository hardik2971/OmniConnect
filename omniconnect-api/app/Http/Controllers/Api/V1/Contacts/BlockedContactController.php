<?php

namespace App\Http\Controllers\Api\V1\Contacts;

use App\Exceptions\WhatsAppException;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Contact;
use App\Services\Contacts\ContactService;
use App\Services\Inbox\ConversationService;
use App\Services\WhatsApp\WhatsAppCloudService;
use App\Support\ApiResponse;
use App\Support\Phone;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * /blocked-contacts — contacts blocked locally and/or on WhatsApp. When connected, the list is reconciled with
 * Meta's block list (numbers blocked from the phone app show up here too).
 */
class BlockedContactController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate(['search' => 'nullable|string|max:100', 'per_page' => 'nullable|integer|min:1|max:100']);
        $this->reconcile();

        $q = Contact::where('is_blocked', true);
        if ($search = trim((string) $request->query('search'))) {
            $digits = Phone::digits($search);
            $q->where(fn ($w) => $w->where('name', 'like', "%{$search}%")->when($digits !== '', fn ($x) => $x->orWhere('wa_id', 'like', "%{$digits}%")));
        }
        $mask = app(ConversationService::class)->shouldMaskPhones($request->user());

        return ApiResponse::paginated($q->orderByDesc('updated_at')->paginate(min(max((int) $request->query('per_page', 20), 1), 100)), 'OK',
            fn (Contact $c) => [
                'id' => $c->id,
                'wa_id' => $mask ? Phone::mask($c->wa_id) : $c->wa_id,
                'name' => $c->name,
                'phone' => $mask ? Phone::mask('+'.$c->wa_id) : '+'.$c->wa_id,
                'blocked_at' => $c->updated_at?->toIso8601String(),
            ]);
    }

    public function destroy(string $waId): JsonResponse
    {
        $waId = Phone::digits($waId);
        $contact = Contact::where('wa_id', $waId)->first();
        $business = Business::findOrFail(Tenant::idOrFail());
        app(ConversationService::class)->setMetaBlockState($business, $waId, false);
        if ($contact) {
            $contact->update(['is_blocked' => false]);
            if ($conversation = $contact->conversation()->first()) {
                app(ConversationService::class)->broadcast($conversation);
            }
        }

        return ApiResponse::success(['wa_id' => $waId], 'Contact unblocked');
    }

    /** Pulls Meta's block list (best effort) and mirrors it onto contacts. */
    private function reconcile(): void
    {
        $business = Business::find(Tenant::idOrFail());
        if (! $business?->phone_number_id || ! $business->access_token) {
            return;
        }
        try {
            $cloud = app(WhatsAppCloudService::class);
            $path = $business->phone_number_id.'/block_users';
            $remote = [];
            $guard = 0;
            do {
                $res = $cloud->graph($business, 'GET', $path, $guard === 0 ? ['limit' => 100] : []);
                foreach ($res['data'] ?? [] as $row) {
                    if (! empty($row['wa_id'])) {
                        $remote[] = Phone::digits($row['wa_id']);
                    }
                }
                $path = $res['paging']['next'] ?? null;
            } while ($path && ++$guard < 20);

            foreach ($remote as $waId) {
                [$contact] = app(ContactService::class)->findOrCreateInbound($business->id, $waId, null);
                if (! $contact->is_blocked) {
                    $contact->update(['is_blocked' => true]);
                }
            }
        } catch (WhatsAppException $e) {
            Log::info('Block list reconcile skipped', ['error' => $e->getMessage()]);
        }
    }
}
