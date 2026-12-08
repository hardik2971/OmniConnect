<?php

namespace App\Http\Controllers\Api\V1\Connectors;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\ConnectorWebhook;
use App\Models\ConnectorWebhookLog;
use App\Services\Connectors\ConnectorWebhookEvents;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Connectors → Webhooks: outgoing webhooks (url + subscribed events + signing secret) and their delivery log. */
class ConnectorWebhookController extends Controller
{
    public function events(): JsonResponse
    {
        return ApiResponse::success(ConnectorWebhookEvents::options(), 'Webhook events retrieved successfully.');
    }

    public function numbers(Request $request): JsonResponse
    {
        /** @var Business|null $business */
        $business = $request->attributes->get('business') ?? Business::find(Tenant::id());

        return ApiResponse::success($business ? [[
            'id' => $business->id,
            'display_name' => $business->display_name ?? 'Default',
            'phone_number' => $business->phone_number ?? '',
        ]] : [], 'Webhook numbers retrieved successfully.');
    }

    public function index(Request $request): JsonResponse
    {
        $query = ConnectorWebhook::query();
        if ($search = trim((string) $request->query('search', ''))) {
            $query->where('url', 'like', "%{$search}%");
        }
        $perPage = min(max((int) $request->query('per_page', $request->query('perPage', 10)), 1), 100);

        return ApiResponse::paginated($query->orderByDesc('created_at')->paginate($perPage), 'Webhooks retrieved successfully.',
            fn (ConnectorWebhook $w) => $this->transform($w));
    }

    public function store(Request $request): JsonResponse
    {
        $this->aliasEvents($request);
        $data = $request->validate([
            'url' => ['required', 'url:http,https', 'max:2048'],
            'status' => ['nullable', Rule::in(['enabled', 'disabled'])],
            'event_types' => ['required', 'array', 'min:1'],
            'event_types.*' => ['string', Rule::in(ConnectorWebhookEvents::all())],
            'secret' => ['nullable', 'string', 'min:16', 'max:255'],
        ]);

        // Plan cap on webhook endpoints is enforced by EnsureEntitlement:webhook_endpoints on the route.
        $webhook = ConnectorWebhook::create([
            'created_by' => $request->user()?->id,
            'url' => trim($data['url']),
            'status' => $data['status'] ?? 'disabled',
            'event_types' => array_values(array_unique($data['event_types'])),
            'secret' => $data['secret'] ?? self::newSecret(),
        ]);

        return ApiResponse::created($this->transform($webhook), 'Webhook created successfully.');
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $webhook = ConnectorWebhook::query()->find($id);
        if (! $webhook) {
            return ApiResponse::error('Webhook not found.', 404);
        }
        $this->aliasEvents($request);
        $data = $request->validate([
            'url' => ['sometimes', 'url:http,https', 'max:2048'],
            'status' => ['sometimes', Rule::in(['enabled', 'disabled'])],
            'event_types' => ['sometimes', 'array', 'min:1'],
            'event_types.*' => ['string', Rule::in(ConnectorWebhookEvents::all())],
            'secret' => ['sometimes', 'string', 'min:16', 'max:255'],
            'regenerate_secret' => ['sometimes', 'boolean'],
        ]);

        if (isset($data['event_types'])) {
            $data['event_types'] = array_values(array_unique($data['event_types']));
        }
        if (! empty($data['regenerate_secret'])) {
            $data['secret'] = self::newSecret();
        }
        unset($data['regenerate_secret']);
        $webhook->update($data);

        return ApiResponse::success($this->transform($webhook->fresh()), 'Webhook updated successfully.');
    }

    public function destroy(string $id): JsonResponse
    {
        $webhook = ConnectorWebhook::query()->find($id);
        if (! $webhook) {
            return ApiResponse::error('Webhook not found.', 404);
        }
        $webhook->delete();

        return ApiResponse::success(null, 'Webhook deleted successfully.');
    }

    public function logs(Request $request): JsonResponse
    {
        $request->validate([
            'event_type' => ['nullable', Rule::in(ConnectorWebhookEvents::all())],
            'event' => ['nullable', Rule::in(ConnectorWebhookEvents::all())],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'webhook_id' => ['nullable', 'uuid'],
        ]);

        $query = ConnectorWebhookLog::query()->with('createdByUser:id,name,email');
        if ($eventType = $request->query('event_type') ?: $request->query('event')) {
            $query->where('event_type', $eventType);
        }
        if ($request->filled('webhook_id')) {
            $query->where('connector_webhook_id', $request->query('webhook_id'));
        }
        if ($request->filled('from')) {
            $query->where('created_at', '>=', \Illuminate\Support\Carbon::parse($request->query('from')));
        }
        if ($request->filled('to')) {
            $query->where('created_at', '<=', \Illuminate\Support\Carbon::parse($request->query('to')));
        }
        if ($search = trim((string) $request->query('search', ''))) {
            $query->where('url', 'like', '%'.addcslashes($search, '%_\\').'%');
        }
        $perPage = min(max((int) $request->query('per_page', $request->query('perPage', 25)), 1), 100);

        return ApiResponse::paginated($query->orderByDesc('created_at')->paginate($perPage), 'Webhook logs retrieved successfully.',
            fn (ConnectorWebhookLog $l) => [
                'id' => $l->id,
                'connector_webhook_id' => $l->connector_webhook_id,
                'url' => $l->url,
                'event_type' => $l->event_type,
                'status_code' => $l->status_code,
                'retries_count' => $l->retries_count,
                'request_payload' => $l->request_payload,
                'response_body' => $l->response_body,
                'last_attempt_at' => $l->last_attempt_at,
                'created_by' => $l->created_by,
                'created_by_user' => $l->createdByUser ? ['id' => $l->createdByUser->id, 'name' => $l->createdByUser->name, 'email' => $l->createdByUser->email] : null,
                'created_at' => $l->created_at,
            ]);
    }

    private function transform(ConnectorWebhook $w): array
    {
        return [
            'id' => $w->id,
            'url' => $w->url,
            'status' => $w->status,
            'event_types' => (array) $w->event_types,
            'secret' => $w->secret,
            'signature_header' => 'X-OmniConnect-Signature',
            'created_by' => $w->created_by,
            'created_at' => $w->created_at,
            'updated_at' => $w->updated_at,
        ];
    }

    private function aliasEvents(Request $request): void
    {
        if (! $request->has('event_types') && $request->has('events')) {
            $request->merge(['event_types' => $request->input('events')]);
        }
    }

    public static function newSecret(): string
    {
        return 'whsec_'.Str::random(40);
    }
}
