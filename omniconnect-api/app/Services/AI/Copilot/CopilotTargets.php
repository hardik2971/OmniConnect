<?php

namespace App\Services\AI\Copilot;

use App\Models\AiChatbot;
use App\Models\AutomationRule;
use App\Models\BotFlow;
use App\Models\BusinessUser;
use App\Models\Campaign;
use App\Models\Contact;
use App\Models\MessageTemplate;
use App\Models\MetaAdAccount;
use App\Models\PipelineStage;
use App\Models\Tag;
use App\Models\VoiceCampaign;
use App\Services\AI\CopilotContext;
use App\Support\Tenant;
use Illuminate\Support\Str;

/**
 * The ids the assistant may put in a suggestion, for the actions this person may suggest: their workspace's
 * chatbots, rules, tags, templates… Only lists of names. Chats come from DATA (which already respects channel limits).
 */
class CopilotTargets
{
    private const LIMIT = 30;

    /** @param  string[]  $roles */
    public function for(array $roles): array
    {
        $can = array_keys(CopilotActions::available($roles));
        $any = fn (string ...$types) => (bool) array_intersect($types, $can);
        $named = fn ($rows, array $extra = []) => $rows->map(fn ($r) => ['id' => $r->id, 'name' => Str::limit((string) $r->name, 80)]
            + array_map(fn ($f) => $f($r), $extra))->values()->all();
        $out = [];

        if ($any('assign_chats')) {
            $members = BusinessUser::query()->where('business_user.business_id', Tenant::idOrFail())->where('business_user.is_active', true)
                ->whereNotNull('business_user.accepted_at')->join('users', 'users.id', '=', 'business_user.user_id')
                ->orderBy('users.name')->limit(50)->get(['users.id', 'users.name']);
            $out['members'] = $named($members);
        }
        if ($any('tag_chats', 'tag_contacts', 'create_campaign_draft')) {
            $out['tags'] = $named(Tag::query()->orderBy('name')->limit(50)->get(['id', 'name']));
        }
        if ($any('tag_contacts', 'create_deal')) {
            $out['contacts'] = Contact::query()->latest()->limit(10)->get(['id', 'name'])
                ->map(fn ($c) => ['id' => $c->id, 'name' => CopilotContext::displayName($c->name)])->all();
        }
        if ($any('create_deal')) {
            $out['deal_stages'] = PipelineStage::query()->with('pipeline:id,name')->where('type', PipelineStage::OPEN)
                ->orderBy('pipeline_id')->orderBy('position')->limit(self::LIMIT)->get()
                ->map(fn ($s) => ['id' => $s->id, 'pipeline' => $s->pipeline?->name, 'stage' => $s->name])->all();
        }
        $on = ['on' => fn ($r) => (bool) $r->is_active];
        if ($any('switch_chatbot')) {
            $out['chatbots'] = $named(BotFlow::query()->latest()->limit(self::LIMIT)->get(['id', 'name', 'is_active']), $on);
        }
        if ($any('switch_rule')) {
            $out['rules'] = $named(AutomationRule::query()->latest()->limit(self::LIMIT)->get(['id', 'name', 'is_active']), $on);
        }
        if ($any('switch_ai_agent')) {
            $out['ai_agents'] = $named(AiChatbot::query()->latest()->limit(self::LIMIT)->get(['id', 'name', 'is_active']), $on);
        }
        if ($any('create_campaign_draft')) {
            $out['templates'] = MessageTemplate::query()->where(fn ($q) => $q->where('status', 'APPROVED')->orWhere(fn ($w) => $w->where('status', 'PENDING')->whereNotNull('meta_template_id')))
                ->latest()->limit(self::LIMIT)->get(['id', 'name', 'language'])->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'language' => $t->language])->all();
        }
        if ($any('unschedule_campaign')) {
            $out['scheduled_campaigns'] = Campaign::query()->where('status', Campaign::STATUS_SCHEDULED)->orderBy('scheduled_at')->limit(10)->get(['id', 'name', 'scheduled_at'])
                ->map(fn ($c) => ['id' => $c->id, 'name' => Str::limit((string) $c->name, 80), 'scheduled_at' => $c->scheduled_at?->toIso8601String()])->all();
        }
        if ($any('pause_voice_campaign')) {
            $out['voice_campaigns'] = $named(VoiceCampaign::query()->whereIn('status', ['running', 'scheduled'])->latest()->limit(10)->get(['id', 'name', 'status']),
                ['status' => fn ($c) => $c->status]);
        }
        if ($any('switch_ad')) {
            $out['meta_ad_account_linked'] = MetaAdAccount::query()->exists();
        }

        return $out;
    }
}
