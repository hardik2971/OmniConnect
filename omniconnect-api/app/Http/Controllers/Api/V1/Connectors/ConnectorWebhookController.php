<?php

namespace App\Http\Controllers\Api\V1\Connectors;

use App\Http\Controllers\Controller;
use App\Jobs\Connectors\DeliverConnectorWebhook;
use App\Models\Business;
use App\Models\ConnectorWebhook;
use App\Models\ConnectorWebhookLog;
use App\Services\Connectors\ConnectorWebhookEvents;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Connectors → Webhooks: outgoing webhooks (url + subscribed events + signing secret) and their delivery log. */
class ConnectorWebhookController extends Controller
{
    /** event_type recorded for dashboard "Send test" deliveries. */
    public const TEST_EVENT = 'test';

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
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->where(fn ($q) => $q->where('url', 'like', $like)->orWhere('name', 'like', $like));
        }
        $perPage = min(max((int) $request->query('per_page', $request->query('perPage', 10)), 1), 100);

        $page = $query->orderByDesc('created_at')->paginate($perPage);

        return ApiResponse::paginated($page, 'Webhooks retrieved successfully.', fn (ConnectorWebhook $w) => $this->transform($w) + $this->health($w->id));
    }

    /**
     * Health of the last three finished deliveries: healthy (the latest succeeded), failing (all
     * failed), degraded (the latest failed) or null when nothing was sent yet.
     *
     * @return array{health: ?string, last_dispatched_at: mixed}
     */
    private function health(string $webhookId): array
    {
        $recent = ConnectorWebhookLog::query()->where('connector_webhook_id', $webhookId)->whereNotNull('last_attempt_at')
            ->orderByDesc('last_attempt_at')->limit(3)->get(['id', 'status_code', 'last_attempt_at']);
        $ok = $recent->map(fn (ConnectorWebhookLog $l) => $l->status_code >= 200 && $l->status_code < 300);

        return [
            'health' => $ok->isEmpty() ? null : ($ok->first() ? 'healthy' : ($ok->contains(true) ? 'degraded' : 'failing')),
            'last_dispatched_at' => $recent->first()?->last_attempt_at,
        ];
    }

    /** Sends a logged delivery again as a new one (same event and payload). */
    public function retry(Request $request, string $id): JsonResponse
    {
        $log = ConnectorWebhookLog::query()->findOrFail($id);
        $webhook = ConnectorWebhook::query()->find($log->connector_webhook_id);
        if (! $webhook) {
            return ApiResponse::error('This webhook was deleted, so the delivery can\'t be sent again.', 422);
        }
        $copy = ConnectorWebhookLog::create([
            'connector_webhook_id' => $webhook->id, 'created_by' => $request->user()->id, 'url' => $webhook->url,
            'event_type' => $log->event_type, 'retries_count' => 0, 'request_payload' => $log->request_payload,
        ]);
        DeliverConnectorWebhook::dispatch($webhook->business_id, $webhook->id, $copy->id);

        return ApiResponse::success($this->transformLog($copy->fresh()), 'Delivery queued.');
    }

    public function store(Request $request): JsonResponse
    {
        $this->aliasEvents($request);
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'url' => ['required', 'url:http,https', 'max:2048'],
            'status' => ['nullable', Rule::in(['enabled', 'disabled'])],
            'event_types' => ['required', 'array', 'min:1'],
            'event_types.*' => ['string', Rule::in(ConnectorWebhookEvents::all())],
            'secret' => ['nullable', 'string', 'min:16', 'max:255'],
        ]);

        // Plan cap on webhook endpoints is enforced by EnsureEntitlement:webhook_endpoints on the route.
        $webhook = ConnectorWebhook::create([
            'created_by' => $request->user()?->id,
            'name' => isset($data['name']) && trim((string) $data['name']) !== '' ? trim($data['name']) : null,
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
            'name' => ['sometimes', 'nullable', 'string', 'max:255'],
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

    /**
     * Sends one signed test delivery right now (regardless of status / subscribed events), logs it
     * like any other delivery and returns the log row so the dashboard can show the result.
     */
    public function test(Request $request, string $id): JsonResponse
    {
        $webhook = ConnectorWebhook::query()->find($id);
        if (! $webhook) {
            return ApiResponse::error('Webhook not found.', 404);
        }

        $log = new ConnectorWebhookLog([
            'connector_webhook_id' => $webhook->id,
            'created_by' => $request->user()?->id,
            'url' => $webhook->url,
            'event_type' => self::TEST_EVENT,
            'retries_count' => 0,
            'request_payload' => [
                'event' => self::TEST_EVENT,
                'timestamp' => now()->toIso8601String(),
                'data' => ['webhook_id' => $webhook->id, 'message' => 'This is a test delivery from OmniConnect.'],
            ],
            'last_attempt_at' => now(),
        ]);
        $log->business_id = $webhook->business_id;
        $log->save();

        $status = DeliverConnectorWebhook::attempt($webhook, $log);
        $ok = $status !== null && $status >= 200 && $status < 300;

        return ApiResponse::success($this->transformLog($log->fresh()) + ['success' => $ok],
            $ok ? 'Test delivery succeeded.' : 'Test delivery failed.');
    }

    public function logs(Request $request): JsonResponse
    {
        $request->validate([
            'event_type' => ['nullable', Rule::in([...ConnectorWebhookEvents::all(), self::TEST_EVENT])],
            'event' => ['nullable', Rule::in([...ConnectorWebhookEvents::all(), self::TEST_EVENT])],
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
            $query->where('created_at', '>=', Carbon::parse($request->query('from')));
        }
        if ($request->filled('to')) {
            $query->where('created_at', '<=', Carbon::parse($request->query('to')));
        }
        if ($search = trim((string) $request->query('search', ''))) {
            $query->where('url', 'like', '%'.addcslashes($search, '%_\\').'%');
        }
        $perPage = min(max((int) $request->query('per_page', $request->query('perPage', 25)), 1), 100);

        return ApiResponse::paginated($query->orderByDesc('created_at')->paginate($perPage), 'Webhook logs retrieved successfully.',
            fn (ConnectorWebhookLog $l) => $this->transformLog($l));
    }

    private function transformLog(ConnectorWebhookLog $l): array
    {
        return [
            'id' => $l->id,
            'connector_webhook_id' => $l->connector_webhook_id,
            'url' => $l->url,
            'event_type' => $l->event_type,
            'status_code' => $l->status_code,
            'response_time_ms' => $l->response_time_ms,
            'retries_count' => $l->retries_count,
            'request_payload' => $l->request_payload,
            'response_body' => $l->response_body,
            'last_attempt_at' => $l->last_attempt_at,
            'created_by' => $l->created_by,
            'created_by_user' => $l->createdByUser ? ['id' => $l->createdByUser->id, 'name' => $l->createdByUser->name, 'email' => $l->createdByUser->email] : null,
            'created_at' => $l->created_at,
        ];
    }

    private function transform(ConnectorWebhook $w): array
    {
        return [
            'id' => $w->id,
            'name' => $w->name,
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
