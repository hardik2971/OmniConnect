<?php

namespace App\Services\AI;

use App\Enums\Role;
use App\Models\Business;
use App\Models\Campaign;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Deal;
use App\Models\Order;
use App\Models\User;
use App\Services\Analytics\DashboardService;
use App\Services\Campaigns\CampaignStatsService;
use App\Services\Crm\PipelineService;
use App\Support\Tenant;
use Illuminate\Support\Str;

/**
 * What the assistant may look at: only figures from the areas the person's role opens
 * (the same areas as the front's rbac.ts). It only reads: changes are suggested through CopilotActions and run
 * when the person presses Confirm.
 */
class CopilotContext
{
    /** Area → roles that may see it. Owner and administrator see every area. */
    private const AREAS = [
        'inbox' => ['operator'],
        'overview' => ['dashboard_viewer'],
        'campaigns' => ['broadcast_manager'],
        'contacts' => ['contact_manager'],
        'deals' => ['contact_manager', 'operator'],
        'orders' => ['automation_manager'],
        'chatbots' => ['automation_manager'],
        'templates' => ['broadcast_manager', 'template_manager'],
        'billing' => ['billing_manager'],
        'developer' => ['developer'],
    ];

    /** Pages the assistant can point to: key → [label, path, area]. */
    private const PAGES = [
        'inbox' => ['Team inbox', '/inbox', 'inbox'],
        'dashboard' => ['Dashboard', '/dashboard', 'overview'],
        'inbox_reports' => ['Inbox analytics', '/analytics/inbox', 'overview'],
        'campaigns' => ['Campaigns', '/campaigns', 'campaigns'],
        'new_campaign' => ['Create a campaign', '/campaigns/new', 'campaigns'],
        'templates' => ['Your templates', '/campaigns/templates/your', 'templates'],
        'contacts' => ['Contacts', '/contacts', 'contacts'],
        'import_contacts' => ['Import contacts', '/contacts/import', 'contacts'],
        'pipelines' => ['Pipelines', '/pipelines', 'deals'],
        'calendar' => ['Calendar', '/calendar', 'deals'],
        'orders' => ['Orders', '/commerce/orders', 'orders'],
        'abandoned_carts' => ['Abandoned carts', '/commerce/abandoned-carts', 'orders'],
        'chatbots' => ['Chatbots', '/automations/chatbots', 'chatbots'],
        'ai_agents' => ['AI agents', '/automations/ai-agents', 'chatbots'],
        'rules' => ['Automation rules', '/automations', 'chatbots'],
        'billing' => ['Your plan', '/billing/your-plan', 'billing'],
        'api' => ['API access', '/connectors/api', 'developer'],
        'help' => ['Help guides', '/help', null],
    ];

    private const MAX_CHATS = 20;

    public function __construct(private DashboardService $dashboard, private CampaignStatsService $campaigns) {}

    /** @param  string[]  $roles */
    public static function allows(array $roles, ?string $area): bool
    {
        return $area === null
            || (bool) array_intersect($roles, Role::superRoles())
            || (bool) array_intersect($roles, self::AREAS[$area] ?? []);
    }

    /** @return array<string, string> page key → label, for the pages this person can open */
    public static function pages(array $roles): array
    {
        return array_map(fn ($p) => $p[0], array_filter(self::PAGES, fn ($p) => self::allows($roles, $p[2])));
    }

    /** @return array{label: string, href: string}|null */
    public static function link(string $key, array $roles): ?array
    {
        $page = self::PAGES[$key] ?? null;

        return $page && self::allows($roles, $page[2]) ? ['label' => $page[0], 'href' => $page[1]] : null;
    }

    /** @return array<string, array> figures per area */
    public function figures(array $roles, ?User $user = null): array
    {
        $out = [];
        foreach (['inbox', 'overview', 'campaigns', 'contacts', 'deals', 'orders'] as $area) {
            if (self::allows($roles, $area)) {
                $out[$area] = $area === 'inbox' ? $this->inbox($user) : $this->{$area}();
            }
        }

        return $out;
    }

    /** Only chats on channels this person may open (see ChannelAccess). */
    private function inbox(?User $user): array
    {
        $unresolved = fn () => Conversation::query()->accessibleBy($user)->whereIn('status', ['open', 'pending'])->whereNotNull('last_message_at')
            ->whereHas('contact', fn ($c) => $c->where('is_blocked', false));
        $chats = $unresolved()->with(['contact:id,name', 'assignee:id,name'])
            ->orderByDesc('unread_count')->orderByDesc('last_message_at')->limit(self::MAX_CHATS)->get();

        return [
            'unresolved_chats' => $unresolved()->count(),
            'with_unread_messages' => $unresolved()->where('unread_count', '>', 0)->count(),
            'not_assigned_to_anyone' => $unresolved()->whereNull('assignee_id')->count(),
            'chats_listed_below' => $chats->count(),
            'chats' => $chats->map(fn (Conversation $c) => [
                'id' => $c->id,
                'contact_id' => $c->contact_id,
                'customer' => self::displayName($c->contact?->name),
                'status' => $c->status,
                'assigned_to' => $c->assignee?->name,
                'unread_messages' => $c->unread_count,
                'last_message' => Str::limit((string) $c->last_message_preview, 160),
                'last_message_was' => $c->last_message_at?->diffForHumans(),
            ])->all(),
        ];
    }

    private function overview(): array
    {
        $keys = [
            'total_contacts', 'contacts_added_this_month', 'contacts_added_last_month', 'messages_sent_this_week', 'messages_sent_last_week',
            'open_conversations', 'unassigned_conversations', 'conversations_in_range', 'automated_conversations', 'resolved_in_range',
            'messages_in_range', 'campaign_funnel', 'average_response_time_seconds',
        ];

        return ['range' => 'Figures ending in _in_range, campaign_funnel and the average response time cover the last 30 days.']
            + array_intersect_key($this->dashboard->overview('30d'), array_flip($keys));
    }

    private function campaigns(): array
    {
        $latest = Campaign::query()->latest()->limit(10)->get();
        $metrics = $this->campaigns->metrics($latest);

        return [
            'total' => Campaign::query()->count(),
            'latest' => $latest->map(fn (Campaign $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'status' => $c->status,
                'sent' => (int) ($metrics[$c->id]['sent_count'] ?? $c->sent_count),
                'delivered' => $metrics[$c->id]['delivered_count'] ?? 0,
                'read' => $metrics[$c->id]['read_count'] ?? 0,
                'replied' => $metrics[$c->id]['replied_count'] ?? 0,
                'failed' => (int) ($metrics[$c->id]['failed_count'] ?? $c->failed_count),
                'created' => $c->created_at?->toDateString(),
            ])->all(),
        ];
    }

    private function contacts(): array
    {
        return [
            'total' => Contact::query()->count(),
            'added_in_last_7_days' => Contact::query()->where('created_at', '>=', now()->subDays(7))->count(),
            'added_in_last_30_days' => Contact::query()->where('created_at', '>=', now()->subDays(30))->count(),
            'by_stage' => Contact::query()->toBase()->selectRaw('lifecycle_stage, COUNT(*) AS n')->groupBy('lifecycle_stage')->pluck('n', 'lifecycle_stage')->all(),
        ];
    }

    private function deals(): array
    {
        $open = Deal::query()->where('status', 'open');
        $closed = fn (string $status) => Deal::query()->where('status', $status)->where('closed_at', '>=', now()->subDays(30));

        return [
            'currency' => Business::find(Tenant::idOrFail())?->crm_currency ?: PipelineService::DEFAULT_CURRENCY,
            'open_deals' => (clone $open)->count(),
            'open_value' => round((float) (clone $open)->sum('value'), 2),
            'won_in_last_30_days' => $closed('won')->count(),
            'won_value_in_last_30_days' => round((float) $closed('won')->sum('value'), 2),
            'lost_in_last_30_days' => $closed('lost')->count(),
        ];
    }

    private function orders(): array
    {
        $recent = fn () => Order::query()->where('created_at', '>=', now()->subDays(30));

        return [
            'range' => 'last 30 days',
            'orders' => $recent()->count(),
            'by_status' => $recent()->toBase()->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status')->all(),
            'paid_by_currency' => $recent()->where('payment_status', 'paid')->toBase()
                ->selectRaw('currency, COUNT(*) AS orders, SUM(total_amount) AS total')->groupBy('currency')->get()->map(fn ($r) => (array) $r)->all(),
        ];
    }

    /** People saved without a name show their number as the name: that stays here. */
    public static function displayName(?string $name): string
    {
        $name = trim((string) $name);

        return $name === '' || preg_match('/\d{6,}/', preg_replace('/[\s\-()+]/', '', $name)) ? 'A customer without a name' : Str::limit($name, 60);
    }
}
