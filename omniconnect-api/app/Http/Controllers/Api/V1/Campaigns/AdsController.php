<?php

namespace App\Http\Controllers\Api\V1\Campaigns;

use App\Exceptions\WhatsAppException;
use App\Http\Controllers\Controller;
use App\Models\MetaAdAccount;
use App\Services\Ads\MetaAdsService;
use App\Services\Connectors\ConnectorException;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** /ads: Meta ad accounts, campaigns and results. */
class AdsController extends Controller
{
    public function __construct(private MetaAdsService $ads) {}

    public function accounts(): JsonResponse
    {
        return ApiResponse::success(MetaAdAccount::query()->orderByDesc('is_default')->orderBy('name')->get()->map(fn ($a) => $this->account($a))->all());
    }

    public function available(): JsonResponse
    {
        return $this->run(fn () => ApiResponse::success($this->ads->available()));
    }

    public function link(Request $request): JsonResponse
    {
        $data = $request->validate(['external_id' => ['required', 'string', 'regex:/^act_\d{3,30}$/']]);

        return $this->run(fn () => ApiResponse::created($this->account($this->ads->link($data['external_id'], $request->user()->id)), 'Ad account linked'));
    }

    public function makeDefault(string $id): JsonResponse
    {
        $a = MetaAdAccount::findOrFail($id);
        MetaAdAccount::whereKeyNot($a->id)->update(['is_default' => false]);
        $a->update(['is_default' => true]);

        return ApiResponse::success($this->account($a), 'Saved');
    }

    public function unlink(string $id): JsonResponse
    {
        $this->ads->unlink(MetaAdAccount::findOrFail($id));

        return ApiResponse::success(null, 'Ad account removed from this workspace');
    }

    public function campaigns(Request $request): JsonResponse
    {
        [$a, $days, $fresh] = $this->scope($request);

        return $this->run(fn () => ApiResponse::success(['account' => $this->account($a), 'days' => $days, 'campaigns' => $this->ads->campaigns($a, $days, $fresh)]));
    }

    public function campaign(Request $request, string $id): JsonResponse
    {
        return $this->run(fn () => ApiResponse::success($this->ads->campaign($id, $this->days($request))));
    }

    public function analytics(Request $request): JsonResponse
    {
        [$a, $days, $fresh] = $this->scope($request);

        return $this->run(fn () => ApiResponse::success($this->ads->analytics($a, $days, $fresh)));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'account_id' => 'required|uuid', 'name' => 'required|string|max:200', 'page_id' => 'required|string|max:40',
            'daily_budget' => 'required|numeric|min:0.5|max:1000000', 'ends_at' => 'nullable|date|after:+1 day',
            'countries' => 'required|array|min:1|max:25', 'countries.*' => ['string', 'regex:/^[A-Z]{2}$/'],
            'age_min' => 'required|integer|between:18,65', 'age_max' => 'required|integer|between:18,65|gte:age_min', 'gender' => ['nullable', Rule::in(['all', 'men', 'women'])],
            // Meta bans accounts that hide these topics, so the person has to answer.
            'special_ad_category' => ['present', 'nullable', Rule::in(['HOUSING', 'EMPLOYMENT', 'FINANCIAL_PRODUCTS_SERVICES', 'ISSUES_ELECTIONS_POLITICS'])],
            'headline' => 'required|string|max:80', 'text' => 'required|string|max:2000',
            'image' => 'required|file|mimes:jpg,jpeg,png|max:8192',
        ]);
        $a = MetaAdAccount::findOrFail($data['account_id']);
        $data['image'] = $request->file('image')->getContent();
        if (! empty($data['ends_at'])) {
            $data['ends_at'] = Carbon::parse($data['ends_at'])->toIso8601String();
        }

        return $this->run(fn () => ApiResponse::created(['id' => $this->ads->create($a, $data)], 'Campaign created. It is switched off until you turn it on.'));
    }

    public function status(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['is_on' => 'required|boolean']);

        return $this->run(function () use ($id, $data) {
            $this->ads->setStatus($id, (bool) $data['is_on']);

            return ApiResponse::success(['id' => $id, 'is_on' => (bool) $data['is_on']], $data['is_on'] ? 'Switched on' : 'Switched off');
        });
    }

    public function destroy(string $id): JsonResponse
    {
        return $this->run(function () use ($id) {
            $this->ads->deleteCampaign($id);

            return ApiResponse::success(null, 'Campaign deleted');
        });
    }

    /** @return array{0: MetaAdAccount, 1: int, 2: bool} */
    private function scope(Request $request): array
    {
        $request->validate(['account_id' => 'nullable|uuid']);
        $a = $request->filled('account_id') ? MetaAdAccount::findOrFail($request->query('account_id')) : MetaAdAccount::query()->orderByDesc('is_default')->firstOrFail();

        return [$a, $this->days($request), $request->boolean('fresh')];
    }

    private function days(Request $request): int
    {
        return (int) ($request->validate(['days' => 'nullable|integer|between:1,90'])['days'] ?? 30);
    }

    private function account(MetaAdAccount $a): array
    {
        return $a->only(['id', 'external_id', 'name', 'business_name', 'currency', 'timezone', 'is_default']);
    }

    private function run(callable $do): JsonResponse
    {
        try {
            return $do();
        } catch (ConnectorException $e) {
            return ApiResponse::error($e->getMessage(), $e->status);
        } catch (WhatsAppException $e) {
            // An expired Facebook sign-in is not this person's session ending.
            return $e->metaCode === 190 ? ApiResponse::error('The sign-in to Facebook has ended. Connect it again.', 409) : $e->render();
        }
    }
}
