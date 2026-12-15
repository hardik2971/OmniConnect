<?php

namespace App\Http\Controllers\Api\V1\PublicApi;

use App\Models\MessageTemplate;
use App\Services\Subscriptions\PlanLimitException;
use App\Support\ApiResponse;
use App\Support\Timezones;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** /public/campaigns — scopes campaigns:read / :write / :send. Delegates to the campaigns module. */
class PublicCampaignController extends PublicApiController
{
    private const SERVICE = 'App\\Services\\Campaigns\\CampaignService';

    private function service(): ?object
    {
        return class_exists(self::SERVICE) ? app(self::SERVICE) : null;
    }

    private function unavailable(): JsonResponse
    {
        return ApiResponse::error('Campaigns are not available on this server.', 501);
    }

    /** Service errors (state/eligibility) are the caller's to fix → 400 with the service message. */
    private function attempt(callable $fn, string $message): JsonResponse
    {
        try {
            return ApiResponse::success($fn(), $message);
        } catch (ValidationException|ModelNotFoundException|PlanLimitException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage() ?: 'Campaign action failed.', 400);
        }
    }

    public function index(Request $request): JsonResponse
    {
        if (! $svc = $this->service()) {
            return $this->unavailable();
        }
        $filters = array_filter($request->only(['search', 'status', 'type', 'page', 'sort', 'order', 'audience_type',
            'reach_method', 'created_from', 'created_to', 'scheduled_from', 'scheduled_to']), fn ($v) => $v !== null && $v !== '');

        return ApiResponse::paginated($svc->paginate($filters, $this->perPage($request)), 'Campaigns fetched successfully.',
            fn ($c) => $svc->transform($c));
    }

    public function show(string $id): JsonResponse
    {
        if (! $svc = $this->service()) {
            return $this->unavailable();
        }
        if (! Str::isUuid($id)) {
            return ApiResponse::error('Campaign not found.', 404);
        }

        return ApiResponse::success($svc->transform($svc->findOrFail($id)), 'Campaign fetched successfully.');
    }

    public function store(Request $request): JsonResponse
    {
        if (! $svc = $this->service()) {
            return $this->unavailable();
        }
        $data = $request->all();
        if (! empty($data['template_id']) && ! empty($data['template_name'])) {
            return ApiResponse::error('Provide either template_id or template_name, not both.', 400);
        }
        if (empty($data['template_id']) && ! empty($data['template_name'])) {
            $template = MessageTemplate::query()->where('name', trim((string) $data['template_name']))
                ->orderByRaw("CASE WHEN status = 'APPROVED' THEN 0 ELSE 1 END")->first();
            if (! $template) {
                return ApiResponse::error("Message template \"{$data['template_name']}\" not found.", 404);
            }
            $data['template_id'] = $template->id;
        }
        unset($data['template_name']);

        $validated = Validator::make($data, $svc::createRules())->validate();

        return $this->attempt(fn () => $svc->transform($svc->create($validated, $this->actor($request))), 'Campaign created successfully.');
    }

    public function limits(): JsonResponse
    {
        if (! $svc = $this->service()) {
            return $this->unavailable();
        }

        return ApiResponse::success($svc->overviewLimits(), 'Campaign limits fetched successfully.');
    }

    public function stats(Request $request): JsonResponse
    {
        if (! $svc = $this->service()) {
            return $this->unavailable();
        }

        return ApiResponse::success($svc->overviewStats($request->only(['search', 'status', 'created_from', 'created_to'])),
            'Campaign stats fetched successfully.');
    }

    public function sendNow(Request $request, string $id): JsonResponse
    {
        if (! $svc = $this->service()) {
            return $this->unavailable();
        }
        $campaign = $svc->findOrFail($id);

        return $this->attempt(fn () => $svc->transform($svc->sendNow($campaign, $this->actor($request))), 'Campaign send started successfully.');
    }

    public function schedule(Request $request, string $id): JsonResponse
    {
        if (! $svc = $this->service()) {
            return $this->unavailable();
        }
        $data = $request->validate(['scheduled_at' => ['required', 'date', 'after:now'], 'timezone' => ['nullable', 'string', 'max:64', Timezones::rule()]]);
        $campaign = $svc->findOrFail($id);

        return $this->attempt(fn () => $svc->transform($svc->schedule($campaign, $data['scheduled_at'], $data['timezone'] ?? null, $this->actor($request))),
            'Campaign scheduled successfully.');
    }
}
