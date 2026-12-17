<?php

namespace App\Services\Settings;

use App\Models\AutomationRule;
use App\Models\BotFlow;
use App\Models\BusinessUser;
use App\Models\Conversation;
use App\Models\InboxSetting;
use App\Models\StaffMember;
use App\Models\Team;
use App\Services\Inbox\ChannelAccess;
use App\Services\Inbox\ConversationService;
use App\Services\Rules\BuiltInRules;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Workspace inbox rules (Settings › Inbox & chatbot) and the engine that applies them:
 *  - auto_assign_mode: off | round_robin | least_busy — new customer messages in an unassigned,
 *    human-handled chat are given to a member of the chat's team (else the default team);
 *  - max_open_per_agent: members already holding this many open/pending chats are skipped (0 = no cap);
 *  - auto_resolve_hours: open/pending chats with no message for this many hours are solved (0 = off);
 *  - welcome message: the built-in "Welcome Message" automation rule (enabled + text).
 */
class InboxSettingsService
{
    public const WELCOME_RULE = 'Welcome Message';

    public function __construct(private BuiltInRules $builtIns) {}

    public function row(?string $businessId = null): ?InboxSetting
    {
        $businessId ??= Tenant::idOrFail();

        return InboxSetting::withoutGlobalScope('business')->where('business_id', $businessId)->first();
    }

    /** Effective rules for a business (defaults when never saved). */
    public function rules(?string $businessId = null): array
    {
        $row = $this->row($businessId);

        return [
            'auto_assign_mode' => $row?->auto_assign_mode ?: 'off',
            'max_open_per_agent' => (int) ($row?->max_open_per_agent ?? 0),
            'auto_resolve_hours' => (int) ($row?->auto_resolve_hours ?? 0),
        ];
    }

    public function get(?string $userId = null): array
    {
        $welcome = $this->welcomeRule($userId);

        return $this->rules() + [
            'welcome_enabled' => (bool) $welcome?->is_active,
            'welcome_message' => (string) ($welcome?->action_config['text'] ?? ''),
            'welcome_rule_id' => $welcome?->id,
        ];
    }

    public function update(array $data, ?string $userId = null): array
    {
        $businessId = Tenant::idOrFail();
        $rules = array_intersect_key($data, InboxSetting::DEFAULTS);
        if ($rules) {
            $row = InboxSetting::query()->firstOrCreate([], InboxSetting::DEFAULTS);
            $row->fill($rules)->save();
        }

        if (array_key_exists('welcome_enabled', $data) || array_key_exists('welcome_message', $data)) {
            $rule = $this->welcomeRule($userId);
            if ($rule) {
                $config = $rule->action_config ?? [];
                if (array_key_exists('welcome_message', $data) && trim((string) $data['welcome_message']) !== '') {
                    $config['text'] = trim((string) $data['welcome_message']);
                    $config['messageType'] ??= 'text';
                }
                $rule->action_config = $config;
                if (array_key_exists('welcome_enabled', $data)) {
                    $rule->is_active = (bool) $data['welcome_enabled'];
                }
                $rule->save();
            }
        }

        return Tenant::run($businessId, fn () => $this->get($userId));
    }

    /** The built-in welcome rule (provisioned on demand). */
    private function welcomeRule(?string $userId): ?AutomationRule
    {
        $businessId = Tenant::idOrFail();
        $find = fn () => AutomationRule::query()->where('built_in', true)->where('name', self::WELCOME_RULE)->first();
        $rule = $find();
        if (! $rule) {
            $this->builtIns->ensure($businessId, $userId);
            $rule = $find();
        }

        return $rule;
    }

    // ── Engine ──────────────────────────────────────────────────────────────

    /**
     * Auto-assigns an unassigned chat after a customer message. Chats the chatbot or AI agent is
     * handling are left alone (they hand over through their own assign steps); when the business
     * has no active chatbot flow every chat is human-handled. Returns the assignee id, if any.
     */
    public function autoAssign(Conversation $c): ?string
    {
        $rules = $this->rules($c->business_id);
        if ($rules['auto_assign_mode'] === 'off' || $c->assignee_id || $c->ai_agent_active) {
            return null;
        }
        if ($c->is_bot_active && BotFlow::query()->where('is_active', true)->exists()) {
            return null;
        }

        $teamId = $c->team_id ?: Team::query()->where('is_default', true)->value('id');
        $userId = $this->pickAgent($c->business_id, $teamId, $rules, $c);
        if (! $userId) {
            return null;
        }

        try {
            app(ConversationService::class)->assign($c, $userId, null, false, null);
        } catch (\Throwable $e) {
            Log::warning('Auto-assignment failed', ['conversation_id' => $c->id, 'error' => $e->getMessage()]);

            return null;
        }

        return $userId;
    }

    /** Candidate = accepted, active member of the team (else of the business), under the open-chat cap. */
    public function pickAgent(string $businessId, ?string $teamId, array $rules, ?Conversation $for = null): ?string
    {
        $members = BusinessUser::query()->where('business_id', $businessId)->where('is_active', true)->whereNotNull('accepted_at');
        // Members marked inactive in the staff directory aren't handed chats; members without a staff profile still are.
        $inactive = StaffMember::withoutGlobalScope('business')->where('business_id', $businessId)
            ->where('is_active', false)->whereNotNull('user_id')->pluck('user_id');
        $memberIds = $members->pluck('user_id')->diff($inactive)->values();
        if ($teamId) {
            $inTeam = DB::table('team_user')->where('team_id', $teamId)->whereIn('user_id', $memberIds)->pluck('user_id');
            if ($inTeam->isNotEmpty()) {
                $memberIds = $inTeam;
            }
        }
        $memberIds = $memberIds->unique()->values();
        if ($for) { // never hand a chat to someone limited to other channels
            $memberIds = collect(app(ChannelAccess::class)->filterUsers($for, $memberIds->all()));
        }
        if ($memberIds->isEmpty()) {
            return null;
        }

        $open = Conversation::withoutGlobalScope('business')->where('business_id', $businessId)
            ->whereIn('assignee_id', $memberIds)->whereIn('status', ['open', 'pending'])
            ->selectRaw('assignee_id, COUNT(*) as c')->groupBy('assignee_id')->pluck('c', 'assignee_id');
        $cap = (int) $rules['max_open_per_agent'];
        $eligible = $memberIds->filter(fn ($id) => $cap <= 0 || (int) ($open[$id] ?? 0) < $cap)->values();
        if ($eligible->isEmpty()) {
            return null;
        }

        if ($rules['auto_assign_mode'] === 'least_busy') {
            return $eligible->sortBy(fn ($id) => [(int) ($open[$id] ?? 0), $id])->first();
        }

        // Round robin: whoever was handed a chat longest ago (never = first).
        $last = Conversation::withoutGlobalScope('business')->where('business_id', $businessId)
            ->whereIn('assignee_id', $eligible)->whereNotNull('assigned_at')
            ->selectRaw('assignee_id, MAX(assigned_at) as last_at')->groupBy('assignee_id')->pluck('last_at', 'assignee_id');

        return $eligible->sortBy(fn ($id) => [(string) ($last[$id] ?? ''), $id])->first();
    }

    /** Solves open/pending chats silent for auto_resolve_hours. Returns how many were solved. */
    public function autoResolveDue(): int
    {
        $solved = 0;
        InboxSetting::withoutGlobalScope('business')->where('auto_resolve_hours', '>', 0)->get()
            ->each(function (InboxSetting $s) use (&$solved) {
                Tenant::run($s->business_id, function () use ($s, &$solved) {
                    $cutoff = now()->subHours($s->auto_resolve_hours);
                    Conversation::query()->whereIn('status', ['open', 'pending'])
                        ->where(fn ($q) => $q->where('last_message_at', '<=', $cutoff)
                            ->orWhere(fn ($q) => $q->whereNull('last_message_at')->where('updated_at', '<=', $cutoff)))
                        ->orderBy('id')->limit(500)->get()
                        ->each(function (Conversation $c) use (&$solved) {
                            try {
                                app(ConversationService::class)->patch($c, ['status' => 'solved'], null);
                                $solved++;
                            } catch (\Throwable $e) {
                                Log::warning('Auto-solve failed', ['conversation_id' => $c->id, 'error' => $e->getMessage()]);
                            }
                        });
                });
            });

        return $solved;
    }
}
