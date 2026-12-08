<?php

namespace App\Http\Controllers\Api\V1\Connectors;

use App\Http\Controllers\Controller;
use App\Jobs\Connectors\ProcessHubspotWebhookEvents;
use App\Services\Connectors\ConnectorException;
use App\Services\Connectors\HubspotService;
use App\Services\Connectors\HubspotSyncService;
use App\Services\Connectors\HubspotWebhookService;
use App\Services\Connectors\HubspotWorkflowService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/** Connectors → HubSpot: OAuth, two-way contact sync, contact webhooks and the workflow custom action. */
class HubspotController extends Controller
{
    public function __construct(private HubspotService $hubspot) {}

    public function connect(): JsonResponse
    {
        try {
            return ApiResponse::success(['url' => $this->hubspot->buildAuthUrl(Tenant::idOrFail())], 'Authorization URL generated.');
        } catch (ConnectorException $e) {
            return ApiResponse::error($e->getMessage(), $e->status);
        }
    }

    /** HubSpot redirects the browser here (no app auth); we bounce back to the integrations page. */
    public function callback(Request $request): RedirectResponse
    {
        $base = rtrim((string) config('services.frontend_url'), '/').'/connectors/integrations';
        $code = (string) $request->query('code', '');
        $state = (string) $request->query('state', '');
        if ($request->filled('error') || $code === '' || $state === '') {
            return redirect()->away($base.'?hubspot=error');
        }
        try {
            $this->hubspot->handleCallback($code, $state);

            return redirect()->away($base.'?hubspot=connected');
        } catch (\Throwable $e) {
            Log::error('HubSpot OAuth callback failed.', ['error' => $e->getMessage()]);

            return redirect()->away($base.'?hubspot=error');
        }
    }

    public function status(): JsonResponse
    {
        return ApiResponse::success($this->hubspot->status(Tenant::idOrFail()), 'HubSpot connection status retrieved.');
    }

    public function disconnect(): JsonResponse
    {
        $this->hubspot->disconnect(Tenant::idOrFail());

        return ApiResponse::success(null, 'HubSpot account disconnected.');
    }

    public function sync(HubspotSyncService $sync): JsonResponse
    {
        if (! $this->hubspot->isConnected(Tenant::idOrFail())) {
            return ApiResponse::error('HubSpot account is not connected. Connect it first.', 400);
        }
        try {
            return ApiResponse::success($sync->backfill(), 'HubSpot sync complete.');
        } catch (ConnectorException $e) {
            return ApiResponse::error('HubSpot sync failed: '.$e->getMessage(), $e->status);
        }
    }

    /** HubSpot pushes contact changes here; verified by signature, acked fast, processed on the queue. */
    public function webhook(Request $request, HubspotWebhookService $service): JsonResponse
    {
        if (! $service->verifySignature($request, config('services.hubspot.webhook_url'))) {
            return ApiResponse::error('Invalid HubSpot signature.', 401);
        }
        $events = json_decode($request->getContent(), true);
        if (is_array($events) && array_is_list($events) && $events) {
            ProcessHubspotWebhookEvents::dispatch($events);
        }

        return ApiResponse::success(null, 'Received.');
    }

    /** Workflow custom action "Send WhatsApp template". Always 200 (HubSpot retries otherwise → duplicate sends). */
    public function workflowAction(Request $request, HubspotWebhookService $service, HubspotWorkflowService $workflow): JsonResponse
    {
        if (! $service->verifySignature($request, config('services.hubspot.workflow_action_url'))) {
            return ApiResponse::error('Invalid HubSpot signature.', 401);
        }
        try {
            $result = $workflow->sendWhatsappTemplate($request->json()->all());
            if (! $result['ok']) {
                Log::warning('[HubSpot workflow] action not completed', ['message' => $result['message']]);
            }

            // HubSpot reads `outputFields` from the response body.
            return response()->json(['success' => $result['ok'], 'message' => $result['message'], 'outputFields' => ['message' => $result['message']]]);
        } catch (\Throwable $e) {
            Log::error('[HubSpot workflow] action error', ['error' => $e->getMessage()]);

            return response()->json(['success' => false, 'message' => 'error', 'outputFields' => ['message' => 'error']]);
        }
    }
}
