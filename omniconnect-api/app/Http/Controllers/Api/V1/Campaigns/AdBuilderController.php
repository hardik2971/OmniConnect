<?php

namespace App\Http\Controllers\Api\V1\Campaigns;

use App\Exceptions\WhatsAppException;
use App\Http\Controllers\Controller;
use App\Models\MediaUpload;
use App\Models\MetaAdAccount;
use App\Models\MetaAdDraft;
use App\Models\MetaLeadForm;
use App\Services\Ads\MetaAdBuilder;
use App\Services\Ads\MetaAdsService;
use App\Services\Ads\MetaLeadFormService;
use App\Services\Connectors\ConnectorException;
use App\Services\Connectors\OAuthAccountService;
use App\Services\Social\Comments\CommentGraph;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * /ads: a whole new campaign for any goal (several ad sets and ads), its estimate, pixels and lead forms, and the
 * Facebook permissions each goal needs.
 */
class AdBuilderController extends Controller
{
    public function __construct(private MetaAdBuilder $builder, private MetaAdsService $ads, private MetaLeadFormService $forms) {}

    /** POST /ads/campaigns with ad_sets. Everything is created switched off. */
    public function store(Request $request): JsonResponse
    {
        $goals = array_keys(MetaAdBuilder::GOALS);
        $media = fn () => Rule::exists('media_uploads', 'id')->where('business_id', Tenant::idOrFail());
        $d = $request->validate([
            'account_id' => 'required|uuid', 'name' => 'required|string|max:200', 'objective' => ['required', Rule::in($goals)],
            'page_id' => 'required|string|max:40',
            'special_ad_category' => ['present', 'nullable', Rule::in(['HOUSING', 'EMPLOYMENT', 'FINANCIAL_PRODUCTS_SERVICES', 'ISSUES_ELECTIONS_POLITICS'])],
            'budget' => 'required|array',
            'budget.level' => ['required', Rule::in(['campaign', 'ad_set'])],
            'budget.type' => ['required', Rule::in(['daily', 'lifetime'])],
            'budget.amount' => 'exclude_unless:budget.level,campaign|required|numeric|min:0.5|max:10000000',
            'budget.bid_strategy' => ['required', Rule::in(['lowest_cost', 'cost_cap'])],
            'budget.bid_amount' => 'exclude_unless:budget.bid_strategy,cost_cap|required|numeric|min:0.01|max:1000000',
            'starts_at' => 'nullable|date|after:now',
            'ends_at' => 'nullable|required_if:budget.type,lifetime|date|after:+1 day'.($request->filled('starts_at') ? '|after:starts_at' : ''),
            'pixel_id' => ['exclude_unless:objective,sales', 'required', 'regex:/^\d{5,30}$/'],
            'conversion_event' => ['exclude_unless:objective,sales', 'nullable', Rule::in(MetaAdBuilder::CONVERSION_EVENTS)],
            'lead_form_id' => ['exclude_unless:objective,leads', 'required', 'regex:/^\d{5,30}$/'],
            'ad_sets' => 'required|array|min:1|max:10',
            'ad_sets.*.name' => 'required|string|max:200',
            'ad_sets.*.age_min' => 'required|integer|between:18,65', 'ad_sets.*.age_max' => 'required|integer|between:18,65|gte:ad_sets.*.age_min',
            'ad_sets.*.gender' => ['nullable', Rule::in(['all', 'men', 'women'])],
            'ad_sets.*.budget' => 'exclude_unless:budget.level,ad_set|required|numeric|min:0.5|max:10000000',
            'ad_sets.*.ads' => 'required|array|min:1|max:10',
            'ad_sets.*.ads.*.name' => 'nullable|string|max:200',
            'ad_sets.*.ads.*.media_id' => ['required', 'uuid', $media()],
            'ad_sets.*.ads.*.cover_media_id' => ['nullable', 'uuid', $media()->where('media_type', 'image')],
            'ad_sets.*.ads.*.text' => 'required|string|max:2000',
            'ad_sets.*.ads.*.headline' => 'required|string|max:100',
            'ad_sets.*.ads.*.description' => 'nullable|string|max:255',
            'ad_sets.*.ads.*.cta' => 'nullable|string|max:40',
            'ad_sets.*.ads.*.link' => ['nullable', 'required_if:objective,traffic,sales', 'url:https,http', 'max:2000'],
            'ad_sets.*.ads.*.url_tags' => ['nullable', 'string', 'max:500', 'regex:/^[^\s#]+$/'],
            'draft_id' => 'nullable|uuid',
        ] + $this->targetingRules('ad_sets.*.'));
        foreach ($d['ad_sets'] as $i => $set) {
            $this->checkPlacements($d['objective'], $d['special_ad_category'] ?? null, $set, "ad_sets.$i.placements");
        }
        $a = MetaAdAccount::findOrFail($d['account_id']);
        $draft = empty($d['draft_id']) ? null : MetaAdDraft::findOrFail($d['draft_id']);
        $d['ad_sets'] = $this->resolveAds($d);
        foreach (['starts_at', 'ends_at'] as $k) {
            $d[$k] = empty($d[$k]) ? null : Carbon::parse($d[$k])->toIso8601String();
        }

        return $this->run(function () use ($a, $d, $draft) {
            // Meta would only refuse it once the campaign and ad sets exist; asked first, nothing is made.
            if ($d['objective'] === 'leads' && ! $this->forms->onPage($d['page_id'], $d['lead_form_id'])) {
                throw ValidationException::withMessages(['lead_form_id' => 'This form is not on the chosen Page. Choose one of its forms.']);
            }
            $made = $this->builder->build($a, $d);
            $this->ads->forget($a);
            if ($d['objective'] === 'leads') {
                // Its leads come into the leads list from now on.
                rescue(fn () => $this->forms->track($d['page_id'], $d['lead_form_id']), report: false);
            }
            $draft?->delete();

            return ApiResponse::created(['id' => $made['campaign_id'], 'ad_sets' => $made['ad_sets']], 'Campaign created. It is switched off until you turn it on.');
        });
    }

    /** POST /ads/estimate — Meta's estimate for one audience and goal. */
    public function estimate(Request $request): JsonResponse
    {
        $d = $request->validate([
            'account_id' => 'required|uuid', 'objective' => ['required', Rule::in(array_keys(MetaAdBuilder::GOALS))], 'page_id' => 'nullable|string|max:40',
            'pixel_id' => ['nullable', 'regex:/^\d{5,30}$/'], 'conversion_event' => ['nullable', Rule::in(MetaAdBuilder::CONVERSION_EVENTS)],
            'special_ad_category' => 'nullable|string|max:40',
            'age_min' => 'required|integer|between:18,65', 'age_max' => 'required|integer|between:18,65|gte:age_min', 'gender' => ['nullable', Rule::in(['all', 'men', 'women'])],
            'daily_budget' => 'nullable|numeric|min:0|max:10000000',
        ] + $this->targetingRules(''));
        $this->checkPlacements($d['objective'], $d['special_ad_category'] ?? null, $d, 'placements');

        return $this->run(fn () => ApiResponse::success($this->builder->estimate(MetaAdAccount::findOrFail($d['account_id']), $d)));
    }

    /** GET /ads/targeting/search?type=interest|location&q= — interests, or cities and regions, from Meta's targeting search. */
    public function searchTargeting(Request $request): JsonResponse
    {
        $d = $request->validate(['type' => ['required', Rule::in(['interest', 'location'])], 'q' => 'required|string|min:2|max:100']);

        return $this->run(fn () => ApiResponse::success($this->builder->search($d['type'], $d['q'])));
    }

    /** GET /ads/audiences?account_id= — saved, custom and lookalike audiences of the ad account. */
    public function audiences(Request $request): JsonResponse
    {
        $d = $request->validate(['account_id' => 'required|uuid']);
        $a = MetaAdAccount::findOrFail($d['account_id']);

        return $this->run(fn () => ApiResponse::success($this->builder->audiences($a)));
    }

    /** GET /ads/placements — the placements each goal can choose by hand. */
    public function placements(): JsonResponse
    {
        return ApiResponse::success(['placements' => array_keys(MetaAdBuilder::PLACEMENTS), 'goals' => MetaAdBuilder::GOAL_PLACEMENTS,
            'special_excludes' => ['whatsapp_status']]);
    }

    /** GET /ads/pixels — pixels of the ad account, for sales campaigns. */
    public function pixels(Request $request): JsonResponse
    {
        $d = $request->validate(['account_id' => 'required|uuid']);

        return $this->run(fn () => ApiResponse::success($this->builder->pixels(MetaAdAccount::findOrFail($d['account_id']))));
    }

    /** GET /ads/permissions — what the Facebook sign-in still has to allow for each goal. */
    public function permissions(OAuthAccountService $accounts, CommentGraph $graph): JsonResponse
    {
        $connected = $accounts->account(OAuthAccountService::META) !== null;
        $granted = $connected ? $graph->grantedPermissions() : null;
        $goals = [];
        foreach (array_keys(MetaAdBuilder::GOALS) as $goal) {
            $needed = array_merge(MetaAdBuilder::PERMISSIONS['base'], MetaAdBuilder::PERMISSIONS[$goal] ?? []);
            $goals[$goal] = ['missing' => $granted === null ? null : array_values(array_diff($needed, $granted))];
        }

        return ApiResponse::success(['connected' => $connected, 'checked' => $granted !== null, 'goals' => $goals]);
    }

    /** GET /ads/lead-forms?page_id= */
    public function leadForms(Request $request): JsonResponse
    {
        $d = $request->validate(['page_id' => 'required|string|max:40']);

        return $this->run(fn () => ApiResponse::success($this->forms->forms($d['page_id'])));
    }

    /** POST /ads/lead-forms — a new Instant Form on the Page. */
    public function storeLeadForm(Request $request): JsonResponse
    {
        $d = $request->validate([
            'page_id' => 'required|string|max:40', 'name' => 'required|string|max:200',
            'questions' => 'required|array|min:1|max:7', 'questions.*' => ['distinct', Rule::in(MetaLeadFormService::QUESTIONS)],
            'privacy_url' => 'required|url:https,http|max:2000', 'privacy_text' => 'nullable|string|max:70',
            'website_url' => 'nullable|url:https,http|max:2000', 'locale' => ['nullable', 'regex:/^[a-z]{2}_[A-Z]{2}$/'],
        ]);

        return $this->run(fn () => ApiResponse::created($this->forms->create($d), 'Form created'));
    }

    /** POST /ads/lead-forms/{formId}/sync — fetch new leads now. */
    public function syncLeadForm(string $formId): JsonResponse
    {
        $form = MetaLeadForm::where('form_id', $formId)->firstOrFail();

        return $this->run(fn () => ApiResponse::success(['new' => $this->forms->sync($form), 'synced_at' => $form->fresh()->leads_synced_at?->toIso8601String()], 'Leads checked'));
    }

    /** Who sees an ad set and where: the same rules for a new campaign's ad sets ($p = 'ad_sets.*.') and for an estimate. */
    private function targetingRules(string $p): array
    {
        $id = ['required', 'regex:/^\d{1,30}$/'];

        return [
            // Countries, or cities and regions, or a saved audience.
            "{$p}countries" => "required_without_all:{$p}locations,{$p}saved_audience_id|nullable|array|max:25", "{$p}countries.*" => ['string', 'regex:/^[A-Z]{2}$/'],
            "{$p}interests" => 'nullable|array|max:50', "{$p}interests.*.id" => ['required', 'regex:/^\d{1,30}$/'], "{$p}interests.*.name" => 'required|string|max:200',
            "{$p}locations" => 'nullable|array|max:50',
            "{$p}locations.*.key" => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9_:-]+$/'], "{$p}locations.*.type" => ['required', Rule::in(['city', 'region'])],
            "{$p}locations.*.name" => 'nullable|string|max:200', "{$p}locations.*.country_code" => ['nullable', 'regex:/^[A-Z]{2}$/'],
            // Around a city, in kilometres (Meta: 17 to 80 km). Regions have none.
            "{$p}locations.*.radius" => 'nullable|integer|between:17,80',
            "{$p}saved_audience_id" => ['nullable', 'regex:/^\d{1,30}$/'],
            "{$p}audiences" => 'nullable|array|max:20', "{$p}audiences.*.id" => $id, "{$p}audiences.*.name" => 'nullable|string|max:200',
            "{$p}excluded_audiences" => 'nullable|array|max:20', "{$p}excluded_audiences.*.id" => $id, "{$p}excluded_audiences.*.name" => 'nullable|string|max:200',
            "{$p}placements" => 'nullable|array', "{$p}placements.mode" => ["required_with:{$p}placements", Rule::in(['automatic', 'manual'])],
            "{$p}placements.positions" => 'nullable|array|max:10', "{$p}placements.positions.*" => 'string|max:40',
        ];
    }

    /** Hand-picked placements must suit the goal and Meta's pairing rules. */
    private function checkPlacements(string $objective, ?string $special, array $t, string $path): void
    {
        if (($t['placements']['mode'] ?? 'automatic') !== 'manual') {
            return;
        }
        if ($problem = MetaAdBuilder::placementProblem($objective, $special, array_values(array_unique($t['placements']['positions'] ?? [])))) {
            throw ValidationException::withMessages([$path => $problem]);
        }
    }

    /** Each ad with its picture or video (and cover), checked against the goal. */
    private function resolveAds(array $d): array
    {
        $goal = MetaAdBuilder::GOALS[$d['objective']];
        $ids = collect($d['ad_sets'])->flatMap(fn ($s) => collect($s['ads'])->flatMap(fn ($ad) => array_filter([$ad['media_id'], $ad['cover_media_id'] ?? null])))->unique()->all();
        $uploads = MediaUpload::whereIn('id', $ids)->get()->keyBy('id');
        // Validated data is built rule by rule, so an ad without a name can come after the next one: back in the order sent.
        ksort($d['ad_sets']);
        foreach ($d['ad_sets'] as &$set) {
            ksort($set['ads']);
        }
        unset($set);
        $errors = [];
        $read = function (MediaUpload $m) {
            return ['key' => $m->id, 'type' => $m->media_type === 'video' ? 'video' : 'image', 'name' => $m->original_name,
                'read' => fn () => Storage::disk($m->disk)->get($m->path) ?? throw new WhatsAppException('The file of this ad is gone. Choose it again.', null, 422)];
        };
        foreach ($d['ad_sets'] as $i => &$set) {
            foreach ($set['ads'] as $j => &$ad) {
                $m = $uploads[$ad['media_id']];
                if (! in_array($m->media_type, ['image', 'video'], true) || $m->disk === 'meta') {
                    $errors["ad_sets.$i.ads.$j.media_id"] = 'Choose a picture or a video.';
                }
                if (! empty($ad['cta']) && ! in_array($ad['cta'], $goal['ctas'], true)) {
                    $errors["ad_sets.$i.ads.$j.cta"] = 'This button does not fit the goal of the campaign.';
                }
                $ad['name'] = trim((string) ($ad['name'] ?? '')) ?: $set['name'].' – ad '.($j + 1);
                $ad['media'] = $read($m);
                $ad['cover'] = ! empty($ad['cover_media_id']) && $m->media_type === 'video' ? $read($uploads[$ad['cover_media_id']]) : null;
            }
        }
        unset($set, $ad);
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $d['ad_sets'];
    }

    private function run(callable $do): JsonResponse
    {
        try {
            return $do();
        } catch (ConnectorException $e) {
            return ApiResponse::error($e->getMessage(), $e->status);
        } catch (WhatsAppException $e) {
            return $e->metaCode === 190 ? ApiResponse::error('The sign-in to Facebook has ended. Connect it again.', 409) : $e->render();
        }
    }
}
