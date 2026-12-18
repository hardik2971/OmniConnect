<?php

namespace App\Services\AI\Copilot;

use App\Enums\Role;
use App\Exceptions\WhatsAppException;
use App\Models\AiChatbot;
use App\Models\BotFlow;
use App\Models\BusinessUser;
use App\Models\Campaign;
use App\Models\CannedResponse;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\MessageTemplate;
use App\Models\MetaAdAccount;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\Tag;
use App\Models\User;
use App\Models\VoiceCampaign;
use App\Services\Ads\MetaAdsService;
use App\Services\AI\CopilotContext;
use App\Services\Bot\BotService;
use App\Services\Campaigns\CampaignException;
use App\Services\Campaigns\CampaignService;
use App\Services\Connectors\ConnectorException;
use App\Services\Contacts\ContactService;
use App\Services\Crm\PipelineService;
use App\Services\Inbox\ChannelAccess;
use App\Services\Inbox\ConversationService;
use App\Services\Rules\RuleException;
use App\Services\Rules\RuleService;
use App\Services\Subscriptions\EntitlementService;
use App\Services\Subscriptions\PlanLimitException;
use App\Support\Phone;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The changes the assistant may suggest. Each one is checked twice: when it is suggested (so the person sees exactly
 * what will happen) and again when they press Confirm (things may have changed). Both checks use the same roles as the
 * page that does it, the same channel limits, and the same services, so the assistant can never do more than the person
 * could do by hand. Nothing here deletes, sends to customers or starts spending, except switching on a Meta ad, which
 * only administrators can do and which carries a warning.
 */
class CopilotActions
{
    /** Most targets in one suggestion (chats, contacts). */
    public const MAX_TARGETS = 20;

    /**
     * type → [roles that may do it (owner and administrator always may), what the model must send].
     * The roles are those of the API route behind the same button in the app; where the route has no gate,
     * the page's area (the front's rbac.ts) is used.
     */
    private const DEFS = [
        'close_chats' => [['operator'], '{"chat_ids": [chat ids from DATA.inbox.chats]}'],
        'reopen_chats' => [['operator'], '{"chat_ids": [chat ids from DATA.inbox.chats]}'],
        'assign_chats' => [['operator'], '{"chat_ids": [...], "user_id": member id from TARGETS.members, or null to leave them unassigned}'],
        'tag_chats' => [['operator'], '{"chat_ids": [...], "tag": tag name (an existing one from TARGETS.tags or a new one)}'],
        'create_quick_reply' => [['operator'], '{"title": up to 100 chars, "body": the reply text, "shortcut": optional letters, digits, - or _}'],
        'tag_contacts' => [['contact_manager', 'operator'], '{"contact_ids": [contact ids from DATA.inbox.chats or TARGETS.contacts], "tag": tag name}'],
        'create_contact' => [['contact_manager', 'operator'], '{"phone": number with country code, as the person wrote it, "name": optional, "email": optional}'],
        'create_deal' => [['contact_manager', 'operator'], '{"title": string, "value": optional number, "contact_id": optional, "stage_id": optional id from TARGETS.deal_stages (default: first stage)}'],
        'switch_chatbot' => [['automation_manager'], '{"chatbot_id": id from TARGETS.chatbots, "on": true|false}'],
        'switch_rule' => [['automation_manager'], '{"rule_id": id from TARGETS.rules, "on": true|false}'],
        'switch_ai_agent' => [['automation_manager'], '{"ai_agent_id": id from TARGETS.ai_agents, "on": true|false}'],
        'create_campaign_draft' => [['broadcast_manager'], '{"name": string, "template_id": optional id from TARGETS.templates, "tag_ids": optional ids from TARGETS.tags (empty = all contacts)}'],
        'unschedule_campaign' => [['broadcast_manager'], '{"campaign_id": id from TARGETS.scheduled_campaigns}'],
        'pause_voice_campaign' => [['broadcast_manager'], '{"voice_campaign_id": id from TARGETS.voice_campaigns}'],
        'switch_ad' => [[], '{"ad_id": the Meta id of a campaign, ad set or ad (digits) the person gave, "on": true|false}'],
    ];

    private const ON_WARNING = 'Once on, it answers or messages customers automatically.';

    public function __construct(
        private ConversationService $conversations,
        private ContactService $contacts,
        private PipelineService $pipelines,
        private BotService $bots,
        private RuleService $rules,
        private CampaignService $campaigns,
    ) {}

    /** @param  string[]  $roles */
    public static function allows(array $roles, string $type): bool
    {
        return isset(self::DEFS[$type])
            && ((bool) array_intersect($roles, Role::superRoles()) || (bool) array_intersect($roles, self::DEFS[$type][0]));
    }

    /** @return array<string, string> type → what to send, for the actions this person may suggest */
    public static function available(array $roles): array
    {
        return array_map(fn ($d) => $d[1], array_filter(self::DEFS, fn ($d, $type) => self::allows($roles, $type), ARRAY_FILTER_USE_BOTH));
    }

    /**
     * Checks a suggestion and describes it. Throws CopilotActionException when it can't be done by this person now.
     *
     * @return array{params: array, title: string, details: string[], warning: ?string}
     */
    public function prepare(string $type, array $params, User $user, array $roles): array
    {
        if (! isset(self::DEFS[$type])) {
            throw new CopilotActionException('The assistant suggested something it can\'t do.');
        }
        if (! self::allows($roles, $type)) {
            throw new CopilotActionException('Your role can\'t do this. Ask an owner or administrator.', 403);
        }

        try {
            $prepared = $this->{Str::camel('prepare_'.$type)}($params, $user);
            $this->enforcePlan($type, $prepared['params']);

            return $prepared;
        } catch (ValidationException $e) {
            throw new CopilotActionException(collect($e->errors())->flatten()->first() ?? 'Something in this suggestion isn\'t valid.');
        } catch (PlanLimitException $e) {
            throw new CopilotActionException($e->getMessage(), $e->status);
        }
    }

    /**
     * The plan feature or limit a change needs, like its page: a lapsed account can do nothing, a switch needs the
     * feature only to switch on (switching off stops something and is always allowed with access).
     */
    public static function planKey(string $type, array $params): string
    {
        $on = (bool) ($params['on'] ?? false);

        return match ($type) {
            'create_contact' => 'contacts_max',
            'switch_chatbot' => $on ? 'chatbot_builder' : 'access',
            'switch_ai_agent' => $on ? 'ai_agent' : 'access',
            // A rule that is on spends automation runs: refused once this month's runs are used up.
            'switch_rule' => $on ? 'automation_triggers_per_month' : 'access',
            'switch_ad' => $on ? 'meta_ads' : 'access',
            default => 'access', // quick replies, chats, tags, deals, drafts, pausing
        };
    }

    /** @throws PlanLimitException */
    private function enforcePlan(string $type, array $params): void
    {
        app(EntitlementService::class)->enforceFeature(Tenant::idOrFail(), self::planKey($type, $params));
    }

    /** Carries out a prepared suggestion. Returns what happened, in one sentence. */
    public function run(string $type, array $params, User $user): string
    {
        try {
            // Checked again right before it runs: the plan may have changed since it was suggested.
            $this->enforcePlan($type, $params);

            return $this->{Str::camel('run_'.$type)}($params, $user);
        } catch (ValidationException $e) {
            throw new CopilotActionException(collect($e->errors())->flatten()->first() ?? 'This could not be done.');
        } catch (CampaignException|RuleException|ConnectorException $e) {
            throw new CopilotActionException($e->getMessage(), $e->status);
        } catch (PlanLimitException $e) {
            throw new CopilotActionException($e->getMessage(), $e->status);
        } catch (WhatsAppException $e) {
            throw new CopilotActionException($e->metaCode === 190 ? 'The sign-in to Facebook has ended. Connect it again.' : $e->getMessage(), 409);
        }
    }

    // ── Chats ──────────────────────────────────────────────────────────────────

    private function prepareCloseChats(array $p, User $user): array
    {
        $chats = $this->chats($p, $user);
        if ($chats->every(fn ($c) => $c->status === 'solved')) {
            throw new CopilotActionException('These chats are already closed.');
        }

        return $this->described(['chat_ids' => $chats->modelKeys()], 'Close '.$this->count($chats->count(), 'chat'), $this->chatNames($chats));
    }

    private function runCloseChats(array $p, User $user): string
    {
        $chats = $this->chats($p, $user)->reject(fn ($c) => $c->status === 'solved');
        $chats->each(fn ($c) => $this->conversations->patch($c, ['status' => 'solved'], $user));

        return 'Closed '.$this->count($chats->count(), 'chat').'.';
    }

    private function prepareReopenChats(array $p, User $user): array
    {
        $chats = $this->chats($p, $user);
        if ($chats->every(fn ($c) => $c->status === 'open')) {
            throw new CopilotActionException('These chats are already open.');
        }

        return $this->described(['chat_ids' => $chats->modelKeys()], 'Reopen '.$this->count($chats->count(), 'chat'), $this->chatNames($chats));
    }

    private function runReopenChats(array $p, User $user): string
    {
        $chats = $this->chats($p, $user)->reject(fn ($c) => $c->status === 'open');
        $chats->each(fn ($c) => $this->conversations->patch($c, ['status' => 'open'], $user));

        return 'Reopened '.$this->count($chats->count(), 'chat').'.';
    }

    private function prepareAssignChats(array $p, User $user): array
    {
        $this->check($p, ['user_id' => ['present', 'nullable', 'uuid']]);
        $chats = $this->chats($p, $user);
        $to = null;
        if ($p['user_id']) {
            $to = $this->member($p['user_id']);
            $blocked = $chats->filter(fn ($c) => ! app(ChannelAccess::class)->filterUsers($c, [$to->id]));
            if ($blocked->isNotEmpty()) {
                throw new CopilotActionException($to->name.' can\'t open some of these chats (their channels are limited).');
            }
        }

        return $this->described(
            ['chat_ids' => $chats->modelKeys(), 'user_id' => $to?->id],
            $to ? 'Assign '.$this->count($chats->count(), 'chat').' to '.Str::limit($to->name, 60) : 'Unassign '.$this->count($chats->count(), 'chat'),
            $this->chatNames($chats),
        );
    }

    private function runAssignChats(array $p, User $user): string
    {
        $chats = $this->chats($p, $user);
        $chats->each(fn ($c) => $this->conversations->assign($c, $p['user_id'], null, null, $user));

        return ($p['user_id'] ? 'Assigned ' : 'Unassigned ').$this->count($chats->count(), 'chat').'.';
    }

    private function prepareTagChats(array $p, User $user): array
    {
        $tag = $this->tagName($p);
        $chats = $this->chats($p, $user);

        return $this->described(['chat_ids' => $chats->modelKeys(), 'tag' => $tag], 'Tag '.$this->count($chats->count(), 'chat').' "'.$tag.'"', $this->chatNames($chats));
    }

    private function runTagChats(array $p, User $user): string
    {
        $chats = $this->chats($p, $user);
        foreach ($chats as $c) {
            $names = $c->tags()->pluck('tags.name')->push($p['tag'])->unique()->values()->all();
            $this->conversations->replaceTags($c, $names, $user);
        }

        return 'Tagged '.$this->count($chats->count(), 'chat').' "'.$p['tag'].'".';
    }

    private function prepareCreateQuickReply(array $p, User $user): array
    {
        $p = $this->check($p, [
            'title' => ['required', 'string', 'max:100', 'regex:/\S/', Rule::unique('canned_responses')->where('business_id', Tenant::idOrFail())],
            'shortcut' => ['nullable', 'string', 'max:50', 'regex:/^\/?[a-z0-9_\-]+$/i'],
            'body' => ['required', 'string', 'max:4096', 'regex:/\S/'],
        ]);
        $shortcut = isset($p['shortcut']) ? strtolower(ltrim($p['shortcut'], '/')) : null;
        $params = ['title' => trim($p['title']), 'shortcut' => $shortcut, 'body' => trim($p['body'])];

        return $this->described($params, 'Add the quick reply "'.$params['title'].'"', array_values(array_filter([
            $shortcut ? 'Shortcut: /'.$shortcut : null,
            Str::limit($params['body'], 300),
        ])));
    }

    private function runCreateQuickReply(array $p, User $user): string
    {
        CannedResponse::create(['title' => $p['title'], 'shortcut' => $p['shortcut'], 'body' => $p['body'], 'created_by' => $user->id]);

        return 'Added the quick reply "'.$p['title'].'".';
    }

    // ── Contacts and deals ─────────────────────────────────────────────────────

    private function prepareTagContacts(array $p, User $user): array
    {
        $tag = $this->tagName($p);
        $contacts = $this->contactList($p);

        return $this->described(['contact_ids' => $contacts->modelKeys(), 'tag' => $tag], 'Tag '.$this->count($contacts->count(), 'contact').' "'.$tag.'"',
            $contacts->map(fn ($c) => CopilotContext::displayName($c->name))->all());
    }

    private function runTagContacts(array $p, User $user): string
    {
        $contacts = $this->contactList($p);
        foreach ($contacts as $contact) {
            $names = $contact->tags()->pluck('tags.name')->push($p['tag'])->unique()->values()->all();
            $contact = $this->contacts->update($contact, ['tags' => $names], $user);
            foreach ($contact->conversations()->get() as $conversation) {
                $this->conversations->broadcast($conversation);
            }
        }

        return 'Tagged '.$this->count($contacts->count(), 'contact').' "'.$p['tag'].'".';
    }

    private function prepareCreateContact(array $p, User $user): array
    {
        $p = $this->check($p, [
            'phone' => ['required', 'string', 'max:32'],
            'name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
        ]);
        $phone = Phone::parse($p['phone']);
        if (! $phone['valid']) {
            throw new CopilotActionException('Give the phone number with its country code, for example +44 7700 900123.');
        }
        if (Contact::query()->where('wa_id', $phone['wa_id'])->exists()) {
            throw new CopilotActionException('A contact with this number already exists.');
        }
        $name = trim((string) ($p['name'] ?? ''));
        $params = ['phone' => '+'.$phone['wa_id'], 'name' => $name === '' ? null : $name, 'email' => $p['email'] ?? null];

        return $this->described($params, 'Add the contact '.($params['name'] ?? $params['phone']),
            array_values(array_filter(['Phone: '.$params['phone'], $params['email'] ? 'Email: '.$params['email'] : null])));
    }

    private function runCreateContact(array $p, User $user): string
    {
        app(EntitlementService::class)->enforceLimit(Tenant::idOrFail(), 'contacts_max', 1,
            "You've reached your plan's contact limit ({limit}). Upgrade to add more.");
        $contact = $this->contacts->create(['contact_no' => $p['phone'], 'name' => $p['name'], 'email' => $p['email']], $user);

        return 'Added '.CopilotContext::displayName($contact->name).' to your contacts.';
    }

    private function prepareCreateDeal(array $p, User $user): array
    {
        $p = $this->check($p, [
            'title' => ['required', 'string', 'max:255', 'regex:/\S/'],
            'value' => ['nullable', 'numeric', 'min:0', 'max:9999999999999'],
            'contact_id' => ['nullable', 'uuid'],
            'stage_id' => ['nullable', 'uuid'],
        ]);
        $contact = empty($p['contact_id']) ? null : (Contact::query()->find($p['contact_id']) ?? throw new CopilotActionException('That contact no longer exists.'));
        $stage = $this->stage($p['stage_id'] ?? null);
        $params = ['title' => trim($p['title']), 'value' => round((float) ($p['value'] ?? 0), 2), 'contact_id' => $contact?->id, 'stage_id' => $stage?->id];

        return $this->described($params, 'Add the deal "'.$params['title'].'"', array_values(array_filter([
            $params['value'] > 0 ? 'Value: '.number_format($params['value'], 2).' '.PipelineService::currency() : null,
            $contact ? 'Contact: '.CopilotContext::displayName($contact->name) : null,
            $stage ? 'Stage: '.$stage->pipeline?->name.', '.$stage->name : 'Stage: the first stage of your main pipeline',
        ])));
    }

    private function runCreateDeal(array $p, User $user): string
    {
        $this->pipelines->ensureDefault();
        $stage = $this->stage($p['stage_id']) ?? $this->firstStage();
        $deal = $this->pipelines->createDeal([
            'title' => $p['title'], 'value' => $p['value'], 'contact_id' => $p['contact_id'], 'stage_id' => $stage->id,
        ], $user);

        return 'Added the deal "'.$deal->title.'" in '.$stage->name.'.';
    }

    // ── Automations ────────────────────────────────────────────────────────────

    private function prepareSwitchChatbot(array $p, User $user): array
    {
        $p = $this->check($p, ['chatbot_id' => ['required', 'uuid'], 'on' => ['required', 'boolean']]);
        $flow = BotFlow::query()->find($p['chatbot_id']) ?? throw new CopilotActionException('That chatbot no longer exists.');
        $on = (bool) $p['on'];
        $this->unchanged((bool) $flow->is_active, $on, 'This chatbot');
        if ($on && ($problems = $this->bots->liveProblems($flow))) {
            throw new CopilotActionException('This chatbot can\'t go live yet: '.Str::limit(implode(' ', array_map(fn ($x) => is_array($x) ? ($x['message'] ?? '') : (string) $x, $problems)), 200));
        }

        return $this->described(['chatbot_id' => $flow->id, 'on' => $on], ($on ? 'Switch on' : 'Switch off').' the chatbot "'.Str::limit($flow->name, 80).'"', [], $on ? self::ON_WARNING : null);
    }

    private function runSwitchChatbot(array $p, User $user): string
    {
        $flow = BotFlow::query()->findOrFail($p['chatbot_id']);
        $this->bots->update($flow, ['is_active' => $p['on']]);

        return 'The chatbot "'.$flow->name.'" is '.($p['on'] ? 'on' : 'off').'.';
    }

    private function prepareSwitchRule(array $p, User $user): array
    {
        $p = $this->check($p, ['rule_id' => ['required', 'uuid'], 'on' => ['required', 'boolean']]);
        $rule = $this->rules->find($p['rule_id']) ?? throw new CopilotActionException('That rule no longer exists.');
        $on = (bool) $p['on'];
        $this->unchanged((bool) $rule->is_active, $on, 'This rule');

        return $this->described(['rule_id' => $rule->id, 'on' => $on], ($on ? 'Switch on' : 'Switch off').' the rule "'.Str::limit($rule->name, 80).'"', [], $on ? self::ON_WARNING : null);
    }

    private function runSwitchRule(array $p, User $user): string
    {
        $rule = $this->rules->find($p['rule_id']) ?? throw new CopilotActionException('That rule no longer exists.');
        $this->rules->toggle($rule, $p['on']);

        return 'The rule "'.$rule->name.'" is '.($p['on'] ? 'on' : 'off').'.';
    }

    private function prepareSwitchAiAgent(array $p, User $user): array
    {
        $p = $this->check($p, ['ai_agent_id' => ['required', 'uuid'], 'on' => ['required', 'boolean']]);
        $agent = AiChatbot::query()->find($p['ai_agent_id']) ?? throw new CopilotActionException('That AI agent no longer exists.');
        $on = (bool) $p['on'];
        $this->unchanged((bool) $agent->is_active, $on, 'This AI agent');

        return $this->described(['ai_agent_id' => $agent->id, 'on' => $on], ($on ? 'Switch on' : 'Switch off').' the AI agent "'.Str::limit($agent->name, 80).'"', [], $on ? self::ON_WARNING : null);
    }

    private function runSwitchAiAgent(array $p, User $user): string
    {
        $agent = AiChatbot::query()->findOrFail($p['ai_agent_id']);
        $agent->update(['is_active' => $p['on']]);

        return 'The AI agent "'.$agent->name.'" is '.($p['on'] ? 'on' : 'off').'.';
    }

    // ── Campaigns ──────────────────────────────────────────────────────────────

    private function prepareCreateCampaignDraft(array $p, User $user): array
    {
        $p = $this->check($p, [
            'name' => ['required', 'string', 'max:255', 'regex:/\S/'],
            'template_id' => ['nullable', 'uuid'],
            'tag_ids' => ['nullable', 'array', 'max:20'],
            'tag_ids.*' => ['uuid'],
        ]);
        $template = null;
        if (! empty($p['template_id'])) {
            $template = MessageTemplate::query()->find($p['template_id']);
            if (! $template || ! CampaignService::isTemplateEligible($template)) {
                throw new CopilotActionException('That template is not approved, so it can\'t be used in a campaign.');
            }
        }
        $tags = Tag::query()->whereIn('id', array_unique($p['tag_ids'] ?? []))->get(['id', 'name']);
        if ($tags->count() !== count(array_unique($p['tag_ids'] ?? []))) {
            throw new CopilotActionException('Some of those tags no longer exist.');
        }
        $params = ['name' => trim($p['name']), 'template_id' => $template?->id, 'tag_ids' => $tags->modelKeys()];

        return $this->described($params, 'Create the draft campaign "'.Str::limit($params['name'], 80).'"', [
            'Message: '.($template ? 'template '.$template->name.' ('.$template->language.')' : 'choose it before sending'),
            'Audience: '.($tags->isEmpty() ? 'all contacts' : 'contacts tagged '.$tags->pluck('name')->implode(', ')),
            'Nothing is sent. You review it and send it from Campaigns.',
        ]);
    }

    private function runCreateCampaignDraft(array $p, User $user): string
    {
        $data = ['name' => $p['name'], 'audience_type' => $p['tag_ids'] ? 'tags' : 'all_contacts', 'tag_ids' => $p['tag_ids'] ?: null];
        if ($p['template_id']) {
            $data += ['reach_method' => Campaign::REACH_TEMPLATE, 'message_template_id' => $p['template_id']];
        }
        Validator::make($data, CampaignService::createRules())->validate();
        $campaign = $this->campaigns->create($data, $user);

        return 'Created the draft campaign "'.$campaign->name.'". Nothing has been sent.';
    }

    private function prepareUnscheduleCampaign(array $p, User $user): array
    {
        $p = $this->check($p, ['campaign_id' => ['required', 'uuid']]);
        $campaign = Campaign::query()->find($p['campaign_id']) ?? throw new CopilotActionException('That campaign no longer exists.');
        if ($campaign->status !== Campaign::STATUS_SCHEDULED) {
            throw new CopilotActionException('Only a scheduled campaign can be stopped this way. This one is '.$campaign->status.'.');
        }

        return $this->described(['campaign_id' => $campaign->id], 'Stop the scheduled campaign "'.Str::limit($campaign->name, 80).'"', [
            'It goes back to drafts and won\'t be sent'.($campaign->scheduled_at ? ' on '.$campaign->scheduled_at->toDayDateTimeString() : '').'.',
        ]);
    }

    private function runUnscheduleCampaign(array $p, User $user): string
    {
        $campaign = $this->campaigns->unschedule($this->campaigns->findOrFail($p['campaign_id']));

        return 'The campaign "'.$campaign->name.'" is back in drafts.';
    }

    private function preparePauseVoiceCampaign(array $p, User $user): array
    {
        $p = $this->check($p, ['voice_campaign_id' => ['required', 'uuid']]);
        $campaign = VoiceCampaign::query()->find($p['voice_campaign_id']) ?? throw new CopilotActionException('That call campaign no longer exists.');
        if (! in_array($campaign->status, ['running', 'scheduled'], true)) {
            throw new CopilotActionException('This call campaign is '.$campaign->status.'.');
        }

        return $this->described(['voice_campaign_id' => $campaign->id], 'Pause the call campaign "'.Str::limit($campaign->name, 80).'"', ['Calls that are already ringing go on.']);
    }

    private function runPauseVoiceCampaign(array $p, User $user): string
    {
        // Same move as the Pause button: only from running or scheduled, in one conditional update.
        $campaign = VoiceCampaign::query()->findOrFail($p['voice_campaign_id']);
        if (! VoiceCampaign::query()->whereKey($campaign->id)->whereIn('status', ['running', 'scheduled'])->update(['status' => 'paused', 'last_error' => null, 'updated_at' => now()])) {
            throw new CopilotActionException('This call campaign is '.$campaign->fresh()->status.'.', 409);
        }

        return 'Paused the call campaign "'.$campaign->name.'".';
    }

    // ── Meta ads (administrators only) ────────────────────────────────────────

    private function prepareSwitchAd(array $p, User $user): array
    {
        $p = $this->check($p, ['ad_id' => ['required', 'regex:/^\d{5,30}$/'], 'on' => ['required', 'boolean']]);
        if (! MetaAdAccount::query()->exists()) {
            throw new CopilotActionException('No Meta ad account is linked. Link one on the Ads page first.');
        }
        $on = (bool) $p['on'];

        return $this->described(['ad_id' => (string) $p['ad_id'], 'on' => $on], ($on ? 'Switch on' : 'Switch off').' Meta ad item '.$p['ad_id'],
            ['A campaign, ad set or ad in your linked ad account.'],
            $on ? 'Switching this on starts spending money from your ad account.' : 'Its ads stop showing until it is switched on again.');
    }

    private function runSwitchAd(array $p, User $user): string
    {
        app(MetaAdsService::class)->setStatus($p['ad_id'], $p['on']);

        return 'Meta ad item '.$p['ad_id'].' is '.($p['on'] ? 'on' : 'off').'.';
    }

    // ── Helpers ────────────────────────────────────────────────────────────────

    private function described(array $params, string $title, array $details = [], ?string $warning = null): array
    {
        return ['params' => $params, 'title' => Str::limit($title, 250), 'details' => array_slice(array_values($details), 0, self::MAX_TARGETS), 'warning' => $warning];
    }

    /** @return array validated input (the given keys only) */
    private function check(array $p, array $rules): array
    {
        return Validator::make($p, $rules)->validate();
    }

    /** Chats the person may open (channel limits included). Every one asked for must be there. */
    private function chats(array $p, User $user): Collection
    {
        $ids = $this->ids($p, 'chat_ids');
        $chats = Conversation::query()->accessibleBy($user)->whereIn('id', $ids)->with('contact:id,name')->get();
        if ($chats->count() !== count($ids)) {
            throw new CopilotActionException('Some of these chats aren\'t available to you.', 404);
        }

        return $chats;
    }

    private function contactList(array $p): Collection
    {
        $ids = $this->ids($p, 'contact_ids');
        $contacts = Contact::query()->whereIn('id', $ids)->get(['id', 'name']);
        if ($contacts->count() !== count($ids)) {
            throw new CopilotActionException('Some of these contacts no longer exist.', 404);
        }

        return $contacts;
    }

    /** @return string[] */
    private function ids(array $p, string $key): array
    {
        $this->check($p, [$key => ['required', 'array', 'min:1', 'max:'.self::MAX_TARGETS], $key.'.*' => ['uuid']]);

        return array_values(array_unique($p[$key]));
    }

    private function chatNames(Collection $chats): array
    {
        return $chats->map(fn ($c) => CopilotContext::displayName($c->contact?->name))->all();
    }

    private function tagName(array $p): string
    {
        $this->check($p, ['tag' => ['required', 'string', 'max:100', 'regex:/\S/']]);

        return trim(preg_replace('/\s+/u', ' ', $p['tag']));
    }

    /** An active member of this workspace. */
    private function member(string $userId): User
    {
        $active = BusinessUser::query()->where('business_id', Tenant::idOrFail())->where('user_id', $userId)
            ->where('is_active', true)->whereNotNull('accepted_at')->exists();

        return ($active ? User::query()->find($userId) : null) ?? throw new CopilotActionException('That teammate is not an active member of this workspace.');
    }

    private function stage(?string $id): ?PipelineStage
    {
        if (! $id) {
            return null;
        }
        $stage = PipelineStage::query()->with('pipeline:id,name')->find($id);
        if (! $stage || $stage->type !== PipelineStage::OPEN) {
            throw new CopilotActionException('That pipeline stage no longer exists.');
        }

        return $stage;
    }

    private function firstStage(): PipelineStage
    {
        $pipeline = Pipeline::query()->orderByDesc('is_default')->orderBy('position')->firstOrFail();

        return PipelineStage::query()->where('pipeline_id', $pipeline->id)->where('type', PipelineStage::OPEN)->orderBy('position')->firstOrFail();
    }

    private function unchanged(bool $now, bool $wanted, string $what): void
    {
        if ($now === $wanted) {
            throw new CopilotActionException($what.' is already '.($now ? 'on' : 'off').'.');
        }
    }

    private function count(int $n, string $noun): string
    {
        return $n.' '.Str::plural($noun, $n);
    }
}
