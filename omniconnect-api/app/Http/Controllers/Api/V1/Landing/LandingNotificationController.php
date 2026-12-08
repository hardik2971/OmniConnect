<?php

namespace App\Http\Controllers\Api\V1\Landing;

use App\Http\Controllers\Controller;
use App\Jobs\Landing\BroadcastLandingNotification;
use App\Jobs\Landing\SendLandingWelcomePush;
use App\Services\Landing\LandingNotificationService;
use App\Services\Landing\WebPushSender;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * /landing-notifications — marketing-website devices + web push.
 * subscribe/unsubscribe/forget are public (rate-limited); send requires the `x-landing-push-secret`
 * header (services.landing.push_admin_secret) — a workspace role can't authorize pushing to the website's visitors.
 */
class LandingNotificationController extends Controller
{
    private const VISITOR_ID = ['regex:/^[a-z0-9]{12}$/'];

    public function __construct(private readonly LandingNotificationService $service) {}

    public function subscribe(Request $request): JsonResponse
    {
        $data = $request->validate([
            'subscription' => ['required_without:visitor_id', 'array'],
            'subscription.endpoint' => ['required_with:subscription', 'string', 'max:2048'],
            'subscription.expirationTime' => ['nullable', 'numeric'],
            'subscription.keys' => ['required_with:subscription', 'array'],
            'subscription.keys.p256dh' => ['required_with:subscription', 'string', 'max:255'],
            'subscription.keys.auth' => ['required_with:subscription', 'string', 'max:255'],
            'visitor_id' => ['required_without:subscription', 'nullable', 'string', ...self::VISITOR_ID],
            'locale' => ['sometimes', 'in:en,pt'],
            'page' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);
        $sub = $data['subscription'] ?? null;
        if ($sub && ! LandingNotificationService::isAllowedEndpoint($sub['endpoint'])) {
            Log::warning('[landing-push] refused subscription for host '.LandingNotificationService::endpointHost($sub['endpoint']));

            return ApiResponse::error('Unsupported push endpoint.', 400);
        }

        [$row, $activated] = $this->service->saveDevice(
            $data['visitor_id'] ?? null,
            $data['locale'] ?? 'en',
            ($data['page'] ?? null) ?: null,
            $sub ? ['endpoint' => $sub['endpoint'], 'p256dh' => $sub['keys']['p256dh'], 'auth' => $sub['keys']['auth']] : null,
        );
        if ($activated) {
            SendLandingWelcomePush::dispatch($row->id)->afterResponse();
        }

        // Acknowledgement only — the row holds push credentials.
        return ApiResponse::success(null, 'Saved.');
    }

    public function unsubscribe(Request $request): JsonResponse
    {
        $data = $request->validate(['endpoint' => ['required', 'string', 'max:2048']]);
        $this->service->deactivate($data['endpoint']);

        return ApiResponse::success(null, 'Unsubscribed.');
    }

    public function forget(Request $request): JsonResponse
    {
        $data = $request->validate(['visitor_id' => ['required', 'string', ...self::VISITOR_ID]]);
        $this->service->forgetVisitor($data['visitor_id']);

        return ApiResponse::success(null, 'Forgotten.');
    }

    public function send(Request $request, WebPushSender $push): JsonResponse
    {
        $secret = (string) config('services.landing.push_admin_secret');
        if ($secret === '') {
            return ApiResponse::error('Not found.', 404);
        }
        if (! hash_equals(hash('sha256', $secret), hash('sha256', (string) $request->header('x-landing-push-secret')))) {
            return ApiResponse::error('Invalid secret.', 401);
        }
        $data = $request->validate([
            'title' => ['required', 'string', 'min:1', 'max:80'],
            'body' => ['required', 'string', 'min:1', 'max:300'],
            'url' => ['sometimes', 'string', 'max:255', 'regex:#^/(?!/)#'],
            'locale' => ['sometimes', 'in:en,pt'],
        ]);
        if (! $push->isConfigured()) {
            return ApiResponse::error('Web push is not configured: set the VAPID keys.', 501);
        }

        $total = $this->service->countRecipients($data['locale'] ?? null);
        if ($total > LandingNotificationService::BACKGROUND_SEND_THRESHOLD) {
            BroadcastLandingNotification::dispatch($data);

            return ApiResponse::success(['total' => $total, 'queued' => true], 'Sending in the background.', 202);
        }

        return ApiResponse::success($this->service->broadcast($data), 'Notifications sent.');
    }
}
