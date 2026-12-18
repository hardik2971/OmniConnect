<?php

namespace App\Services\Ads;

use App\Exceptions\WhatsAppException;
use App\Jobs\Ads\FetchMetaLead;
use App\Models\AdLead;
use App\Models\BusinessUser;
use App\Models\Contact;
use App\Models\MetaLeadForm;
use App\Services\Connectors\ConnectorException;
use App\Services\Connectors\MetaPagesService;
use App\Services\Notifications\NotificationService;
use App\Services\Shopify\ShopifyPhone;
use App\Services\WhatsApp\WhatsAppCloudService;
use Illuminate\Support\Carbon;

/**
 * Instant Forms (lead ads): the forms of a Page, a new form, and the leads people leave in them. Leads arrive by the Page
 * webhook "leadgen" and, as a backstop, by a regular check of every form in use. Reading leads needs leads_retrieval.
 */
class MetaLeadFormService
{
    public const QUESTIONS = ['FULL_NAME', 'EMAIL', 'PHONE', 'CITY', 'COMPANY_NAME', 'JOB_TITLE', 'ZIP'];

    private const LEAD_FIELDS = 'id,created_time,ad_id,ad_name,form_id,field_data';

    public function __construct(private MetaPagesService $pages, private WhatsAppCloudService $graph) {}

    /** Forms of a Page, newest first, saying which ones bring leads here. */
    public function forms(string $pageId): array
    {
        $page = $this->pages->find($pageId);
        $tracked = MetaLeadForm::where('page_id', $pageId)->get()->keyBy('form_id');
        $rows = $this->call($page, 'GET', $page['id'].'/leadgen_forms', ['fields' => 'id,name,status,locale,leads_count,created_time', 'limit' => 100])['data'] ?? [];

        return array_map(fn ($f) => ['id' => (string) $f['id'], 'name' => $f['name'] ?? (string) $f['id'], 'status' => strtolower($f['status'] ?? 'active'),
            'leads_count' => isset($f['leads_count']) ? (int) $f['leads_count'] : null, 'created_at' => $f['created_time'] ?? null,
            'tracked' => $tracked->has((string) $f['id']), 'webhook' => (bool) $tracked->get((string) $f['id'])?->webhook], $rows);
    }

    /**
     * A new form on the Page. Meta asks for a privacy policy link on every form.
     *
     * @param  array{page_id: string, name: string, questions: list<string>, privacy_url: string, privacy_text?: ?string, website_url?: ?string, locale?: ?string}  $d
     */
    public function create(array $d): array
    {
        $page = $this->pages->find($d['page_id']);
        $res = $this->call($page, 'POST', $page['id'].'/leadgen_forms', array_filter([
            'name' => $d['name'],
            'questions' => array_map(fn ($q) => ['type' => $q, 'key' => strtolower($q)], $d['questions']),
            'privacy_policy' => array_filter(['url' => $d['privacy_url'], 'link_text' => $d['privacy_text'] ?? null]),
            'follow_up_action_url' => $d['website_url'] ?? null,
            'locale' => $d['locale'] ?? null,
        ]));
        $form = $this->track($page, (string) $res['id'], $d['name']);

        return ['id' => $form->form_id, 'name' => $form->name, 'status' => 'active', 'leads_count' => 0, 'created_at' => now()->toIso8601String(), 'tracked' => true, 'webhook' => $form->webhook];
    }

    /** Leads of this form come here from now on. The Page is asked to send them at once (best effort; the regular check covers the rest). */
    public function track(array|string $page, string $formId, ?string $name = null): MetaLeadForm
    {
        $page = is_array($page) ? $page : $this->pages->find($page);
        $form = MetaLeadForm::firstOrNew(['form_id' => $formId]);
        $form->fill(['page_id' => $page['id'], 'name' => $name ?? $form->name])->save();
        if (! $form->webhook) {
            $form->update(['webhook' => $this->subscribe($page)]);
        }

        return $form;
    }

    /** Pages of 100 leads read in one run; a form with more goes on from the same place in the next run. */
    public const PAGES_PER_RUN = 10;

    /**
     * Fetches new leads of a form from Meta. Returns how many were new. A run reads at most PAGES_PER_RUN pages: when
     * more are left, Meta's cursor is kept and the watermark stays where it was, so the next run reads the rest.
     */
    public function sync(MetaLeadForm $form): int
    {
        try {
            $page = $this->pages->find($form->page_id);
            $query = ['fields' => self::LEAD_FIELDS, 'limit' => 100];
            if ($form->leads_synced_at) {
                // A little overlap: a lead is only stored once.
                $query['filtering'] = json_encode([['field' => 'time_created', 'operator' => 'GREATER_THAN', 'value' => $form->leads_synced_at->copy()->subMinutes(10)->getTimestamp()]]);
            }
            $resuming = (bool) $form->leads_cursor;
            if ($resuming) {
                $query['after'] = $form->leads_cursor;
            }
            // The watermark this pass moves to once it has read everything: when the pass began, not when it ended.
            $started = $resuming && $form->leads_pass_started_at ? $form->leads_pass_started_at : now();
            $new = [];
            $after = null;
            for ($i = 0; $i < self::PAGES_PER_RUN; $i++) {
                try {
                    $res = $this->call($page, 'GET', $form->form_id.'/leads', $query);
                } catch (WhatsAppException $e) {
                    if ($resuming && $i === 0 && $e->metaCode !== 190) {
                        // The kept cursor may have run out: the next run starts again from the watermark (nothing is skipped).
                        $form->update(['leads_cursor' => null, 'leads_pass_started_at' => null]);
                    }
                    throw $e;
                }
                foreach ($res['data'] ?? [] as $lead) {
                    $stored = $this->store($form, $lead);
                    if ($stored->wasRecentlyCreated) {
                        $new[] = $stored;
                    }
                }
                $after = isset($res['paging']['next']) ? ($res['paging']['cursors']['after'] ?? null) : null;
                if (! $after) {
                    break;
                }
                $query['after'] = $after;
            }
            $form->update($after
                ? ['leads_cursor' => mb_substr((string) $after, 0, 512), 'leads_pass_started_at' => $started, 'last_error' => null]
                : ['leads_synced_at' => $started, 'leads_cursor' => null, 'leads_pass_started_at' => null, 'last_error' => null]);
            $this->announce($form, $new);

            return count($new);
        } catch (WhatsAppException|ConnectorException $e) {
            $form->update(['last_error' => mb_substr($e->getMessage(), 0, 1000)]);
            throw $e;
        }
    }

    /** One lead the webhook told us about. */
    public function fetch(MetaLeadForm $form, string $leadgenId): AdLead
    {
        $page = $this->pages->find($form->page_id);
        $lead = $this->store($form, $this->call($page, 'GET', $leadgenId, ['fields' => self::LEAD_FIELDS]));
        if ($lead->wasRecentlyCreated) {
            $this->announce($form, [$lead]);
        }

        return $lead;
    }

    /** Whether the Instant Form is one of this Page's. A form Meta won't show with the Page's token is not. */
    public function onPage(string $pageId, string $formId): bool
    {
        $page = $this->pages->find($pageId);
        try {
            $res = $this->call($page, 'GET', $formId, ['fields' => 'id,page']);
        } catch (WhatsAppException $e) {
            if ($e->metaCode === 190) {
                throw $e;
            }

            return false;
        }

        return (string) ($res['page']['id'] ?? '') === (string) $page['id'];
    }

    /**
     * Tells the people who handle leads (owners, administrators, contact managers, operators) about new leads. Leads
     * left before the form came here (the first check of a form already in use) are brought in quietly.
     *
     * @param  list<AdLead>  $leads
     */
    private function announce(MetaLeadForm $form, array $leads): void
    {
        $since = $form->created_at;
        $leads = array_values(array_filter($leads, fn (AdLead $l) => ! $since || ! $l->referred_at || $l->referred_at->greaterThanOrEqualTo($since)));
        if (! $leads) {
            return;
        }
        rescue(function () use ($form, $leads) {
            $roles = ['owner', 'administrator', 'contact_manager', 'operator'];
            $to = BusinessUser::where('business_id', $form->business_id)->where('is_active', true)->whereNotNull('accepted_at')->get()
                ->filter(fn (BusinessUser $m) => array_intersect((array) $m->roles, $roles))->pluck('user_id')->values()->all();
            if (! $to) {
                return;
            }
            $name = $form->name ?: 'an Instant Form';
            $one = count($leads) === 1 ? $leads[0] : null;
            app(NotificationService::class)->notify($form->business_id, $to, 'system',
                $one ? "New lead from $name" : count($leads)." new leads from $name",
                $one ? ($one->name ?: $one->phone ?: $one->email ?: 'Someone left their details.') : 'Open the leads list to see them.',
                ['link' => '/contacts/leads', 'form_id' => $form->form_id]);
        }, report: true);
    }

    /** Leads from the Page webhook: one job per workspace that collects from the form. */
    public static function route(array $entry): void
    {
        foreach ($entry['changes'] ?? [] as $change) {
            $v = (array) ($change['value'] ?? []);
            if (($change['field'] ?? '') !== 'leadgen' || empty($v['leadgen_id']) || empty($v['form_id'])) {
                continue;
            }
            MetaLeadForm::withoutGlobalScopes()->where('form_id', (string) $v['form_id'])->get()
                ->each(fn (MetaLeadForm $f) => FetchMetaLead::dispatch($f->business_id, $f->id, (string) $v['leadgen_id']));
        }
    }

    public function store(MetaLeadForm $form, array $lead): AdLead
    {
        $answers = array_values(array_map(fn ($f) => ['name' => (string) ($f['name'] ?? ''), 'values' => array_map('strval', (array) ($f['values'] ?? []))], (array) ($lead['field_data'] ?? [])));
        $get = fn (string ...$names) => collect($answers)->first(fn ($a) => in_array(strtolower($a['name']), $names, true))['values'][0] ?? null;
        $name = $get('full_name') ?? trim(($get('first_name') ?? '').' '.($get('last_name') ?? '')) ?: null;
        $email = $get('email');
        $phone = $get('phone_number', 'phone');

        return AdLead::firstOrCreate(['leadgen_id' => (string) $lead['id']], [
            'contact_id' => $this->contact($phone, $name, $email)?->id,
            'source_type' => 'form', 'source_id' => isset($lead['ad_id']) ? mb_substr((string) $lead['ad_id'], 0, 64) : null,
            'headline' => mb_substr((string) ($form->name ?? $lead['ad_name'] ?? ''), 0, 255) ?: null,
            'form_id' => $form->form_id, 'name' => $name ? mb_substr($name, 0, 255) : null, 'email' => $email ? mb_substr($email, 0, 255) : null,
            'phone' => $phone ? mb_substr($phone, 0, 32) : null, 'answers' => $answers,
            'referred_at' => isset($lead['created_time']) ? Carbon::parse($lead['created_time'])->utc() : now(),
        ]);
    }

    /** The person as a contact when they gave a phone number. They did not agree to marketing messages, so campaigns stay off. */
    private function contact(?string $phone, ?string $name, ?string $email): ?Contact
    {
        $waId = ShopifyPhone::toWaId($phone);
        if (! $waId) {
            return null;
        }
        $contact = Contact::where('wa_id', $waId)->first();
        if ($contact) {
            if (! $contact->email && $email) {
                $contact->update(['email' => $email]);
            }

            return $contact;
        }
        [$code, $national] = ShopifyPhone::split($waId);

        return Contact::create(['name' => $name ?: $waId, 'country_code' => $code, 'phone' => $national, 'wa_id' => $waId, 'email' => $email,
            'source' => 'meta_lead_form', 'allow_campaign' => false]);
    }

    /** Adds "leadgen" to the fields the Page sends us, keeping the ones already there. */
    private function subscribe(array $page): bool
    {
        return (bool) rescue(function () use ($page) {
            $apps = $this->call($page, 'GET', $page['id'].'/subscribed_apps', [])['data'] ?? [];
            $ours = collect($apps)->first(fn ($a) => (string) ($a['id'] ?? '') === (string) config('services.meta.app_id'));
            $fields = array_values(array_unique(array_merge($ours['subscribed_fields'] ?? [], ['leadgen'])));
            $this->call($page, 'POST', $page['id'].'/subscribed_apps', ['subscribed_fields' => implode(',', $fields)]);

            return true;
        }, false, report: false);
    }

    /** Lead forms and leads are read and made with the Page's own token. */
    private function call(array $page, string $method, string $path, array $data = []): array
    {
        $url = config('services.meta.graph_url').'/'.config('services.meta.ads_version').'/'.$path;

        return $this->graph->graphWithToken($page['access_token'], $method, $url, $data, 'Facebook did not accept the request.');
    }
}
