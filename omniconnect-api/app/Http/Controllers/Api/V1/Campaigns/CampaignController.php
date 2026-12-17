<?php

namespace App\Http\Controllers\Api\V1\Campaigns;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Services\Campaigns\CampaignChannels;
use App\Services\Campaigns\CampaignDispatcher;
use App\Services\Campaigns\CampaignException;
use App\Services\Campaigns\CampaignService;
use App\Support\ApiResponse;
use App\Support\Timezones;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/** /api/v1/campaigns — broadcast + drip campaigns (port of campaign.controller). */
class CampaignController extends Controller
{
    public function __construct(private CampaignService $campaigns, private CampaignDispatcher $dispatcher) {}

    private function listRules(): array
    {
        return [
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'sort' => ['sometimes', 'nullable', 'string', 'max:64'],
            'order' => ['sometimes', 'nullable', Rule::in(['asc', 'desc'])],
            'status' => ['sometimes', 'nullable', Rule::in(Campaign::STATUSES)],
            'type' => ['sometimes', 'nullable', Rule::in(['single_send', 'drip'])],
            'channel' => ['sometimes', 'nullable', Rule::in(CampaignService::channelTypes())],
            'from' => ['sometimes', 'nullable', 'date'],
            'to' => ['sometimes', 'nullable', 'date'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate($this->listRules());
        $page = $this->campaigns->paginate($filters, (int) ($filters['per_page'] ?? 20));
        $rows = collect($this->campaigns->transformMany($page->items()))->keyBy('id');

        return ApiResponse::paginated($page, 'Campaigns fetched successfully.', fn ($c) => $rows[$c->id]);
    }

    /** The channels a campaign can send on, and who each one reaches. */
    public function channels(CampaignChannels $channels): JsonResponse
    {
        return ApiResponse::success($channels->options(), 'Campaign channels fetched successfully.');
    }

    public function limits(): JsonResponse
    {
        return ApiResponse::success($this->campaigns->overviewLimits(), 'Campaign limits fetched successfully.');
    }

    public function stats(Request $request): JsonResponse
    {
        $filters = $request->validate($this->listRules());

        return ApiResponse::success($this->campaigns->overviewStats($filters), 'Campaign stats fetched successfully.');
    }

    public function export(Request $request): Response
    {
        $filters = $request->validate($this->listRules());
        $csv = $this->campaigns->exportCsv($filters);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="campaigns-overview.csv"',
        ]);
    }

    public function show(string $id): JsonResponse
    {
        return ApiResponse::success($this->campaigns->detail($this->campaigns->findOrFail($id)), 'Campaign fetched successfully.');
    }

    public function recipients(Request $request, string $id): JsonResponse
    {
        $query = $request->validate([
            'group' => ['sometimes', 'nullable', Rule::in(['sent', 'not_sent'])],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $campaign = $this->campaigns->findOrFail($id);
        $mask = CampaignService::shouldMask($request->attributes->get('business'), (array) $request->attributes->get('roles', []));

        return ApiResponse::success($this->campaigns->recipients($campaign, $query, $mask), 'Campaign recipients fetched successfully.');
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(CampaignService::createRules());

        return $this->attempt(fn () => ApiResponse::created(
            $this->campaigns->detail($this->campaigns->create($data, $request->user())),
            'Campaign created successfully.'
        ));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $campaign = $this->campaigns->findOrFail($id);
        $data = $request->validate(CampaignService::updateRules());

        return $this->attempt(fn () => ApiResponse::success(
            $this->campaigns->detail($this->campaigns->update($campaign, $data)),
            'Campaign updated successfully.'
        ));
    }

    public function destroy(string $id): JsonResponse
    {
        $campaign = $this->campaigns->findOrFail($id);

        return $this->attempt(function () use ($campaign) {
            $this->campaigns->delete($campaign);

            return ApiResponse::success(['id' => $campaign->id], 'Campaign deleted successfully.');
        });
    }

    public function audienceCounts(Request $request): JsonResponse
    {
        $spec = $request->validate(CampaignService::audienceRules());

        return ApiResponse::success($this->campaigns->audienceCounts($spec), 'Audience counts fetched successfully.');
    }

    public function audienceInvalidContacts(Request $request): JsonResponse
    {
        $spec = $request->validate(CampaignService::audienceRules());

        return ApiResponse::success(['contact_ids' => $this->campaigns->invalidContactIds($spec)], 'Audience invalid contacts fetched successfully.');
    }

    public function schedule(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'scheduled_at' => ['required', 'date'],
            'timezone' => ['sometimes', 'nullable', 'string', 'max:64', Timezones::rule()],
        ]);
        $campaign = $this->campaigns->findOrFail($id);

        return $this->attempt(fn () => ApiResponse::success(
            $this->campaigns->detail($this->campaigns->schedule($campaign, (string) $data['scheduled_at'], $data['timezone'] ?? null, $request->user())),
            'Campaign scheduled successfully.'
        ));
    }

    public function sendNow(Request $request, string $id): JsonResponse
    {
        $campaign = $this->campaigns->findOrFail($id);

        return $this->attempt(fn () => ApiResponse::success(
            $this->campaigns->detail($this->campaigns->sendNow($campaign, $request->user())),
            'Campaign send started successfully.'
        ));
    }

    public function unschedule(string $id): JsonResponse
    {
        $campaign = $this->campaigns->findOrFail($id);

        return $this->attempt(fn () => ApiResponse::success(
            $this->campaigns->detail($this->campaigns->unschedule($campaign)),
            'Campaign moved back to drafts.'
        ));
    }

    public function resendFailed(string $id): JsonResponse
    {
        $campaign = $this->campaigns->findOrFail($id);

        return $this->attempt(fn () => ApiResponse::success($this->dispatcher->resendFailed($campaign), 'Failed recipients queued for resend.'));
    }

    public function resendRecipient(string $id, string $contactId): JsonResponse
    {
        $campaign = $this->campaigns->findOrFail($id);

        return $this->attempt(function () use ($campaign, $contactId) {
            $result = $this->dispatcher->resendRecipient($campaign, $contactId);
            $recipient = $result['recipient'];
            $message = $result['outcome'] === 'sent' || in_array($recipient['status'], ['sent', 'delivered', 'read'], true)
                ? 'Message resent successfully.'
                : ($recipient['error_message'] ?: 'WhatsApp rejected the message again.');

            // Still failing is not a request error: 200 with the refreshed row and Meta's reason.
            return ApiResponse::success($recipient, $message);
        });
    }

    private function attempt(callable $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (CampaignException $e) {
            return ApiResponse::error($e->getMessage(), $e->status);
        }
    }
}
