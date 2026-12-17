<?php

namespace Tests\Feature\Growth;

use App\Models\BotFlow;
use App\Models\BotNode;
use App\Models\Business;
use App\Models\BusinessUser;
use App\Models\ChannelConnection;
use App\Models\CommentEvent;
use App\Models\CommentRule;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\AI\ClaudeClient;
use App\Support\Tenant;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Core\CoreTestCase;

class CommentToDmTest extends CoreTestCase
{
    /** @var array<int, array{url: string, data: array, method: string}> */
    private array $calls = [];

    private int $n = 100;

    /** Permissions the Facebook sign-in reports. */
    private array $granted = [
        'pages_show_list', 'pages_messaging', 'pages_manage_metadata', 'pages_read_engagement', 'pages_read_user_content', 'pages_manage_engagement',
        'instagram_basic', 'instagram_manage_messages', 'instagram_manage_comments',
    ];

    /** When true, Meta refuses the "feed" field (the Page token lacks the permission). */
    private bool $refuseFeed = false;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://api.test', 'services.meta.app_id' => 'app', 'services.frontend_url' => 'https://front.test']);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function ($r) {
            $url = strtok($r->url(), '?');
            $this->calls[] = ['url' => $url, 'data' => $r->data(), 'method' => $r->method()];

            return match (true) {
                str_ends_with($url, '/subscribed_apps') && $this->refuseFeed && str_contains((string) ($r->data()['subscribed_fields'] ?? ''), 'feed') => Http::response(['error' => ['message' => '(#200) Requires pages_read_user_content permission', 'code' => 200]], 403),
                str_ends_with($url, '/me/permissions') => Http::response(['data' => array_map(fn ($p) => ['permission' => $p, 'status' => 'granted'], $this->granted)]),
                str_ends_with($url, '/me/accounts') => Http::response(['data' => [['id' => '777', 'name' => 'My Shop', 'access_token' => 'PAGE', 'instagram_business_account' => ['id' => '888', 'username' => 'myshop']]]]),
                str_ends_with($url, '/me') => Http::response(['id' => '777', 'name' => 'My Shop', 'instagram_business_account' => ['id' => '888', 'username' => 'myshop', 'name' => 'My Shop IG']]),
                str_ends_with($url, '/oauth/access_token') => Http::response(['access_token' => 'USER', 'expires_in' => 5000000]),
                ($r->data()['recipient']['comment_id'] ?? '') === 'fail_dm' => Http::response(['error' => ['message' => 'This person can\'t be messaged.', 'code' => 10]], 400),
                str_ends_with($url, '/777/messages') => Http::response(isset($r->data()['recipient']['comment_id'])
                    ? ['recipient_id' => 'psid_'.$r->data()['recipient']['comment_id'], 'message_id' => 'm_'.(++$this->n)]
                    : ['recipient_id' => $r->data()['recipient']['id'] ?? null, 'message_id' => 'm_'.(++$this->n)]),
                str_ends_with($url, '/777/posts') => Http::response(['data' => [['id' => '777_1', 'message' => 'Launch', 'full_picture' => 'https://cdn.test/a.jpg', 'permalink_url' => 'https://fb.test/1', 'created_time' => '2026-12-01T10:00:00+0000']]]),
                str_ends_with($url, '/888/media') => Http::response(['data' => [['id' => 'ig_m1', 'caption' => 'Reel', 'media_type' => 'VIDEO', 'thumbnail_url' => 'https://cdn.test/t.jpg', 'permalink' => 'https://ig.test/p/1']]]),
                str_ends_with($url, '/comments'), str_ends_with($url, '/replies') => Http::response(['id' => 'reply_'.(++$this->n)]),
                default => Http::response(['success' => true]),
            };
        });
    }

    private function outside(): static
    {
        Tenant::set(null);
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this;
    }

    private function connectPage(): array
    {
        parse_str(parse_url($this->api()->postJson('/api/v1/connected-accounts/meta/start')->json('data.url'), PHP_URL_QUERY), $q);
        $this->api()->postJson('/api/v1/connected-accounts/meta/finish', ['code' => 'abc', 'state' => $q['state']])->assertOk();
        $fb = $this->api()->postJson('/api/v1/channels', ['type' => 'messenger', 'page_id' => '777'])->assertCreated()->json('data.id');
        $ig = $this->api()->postJson('/api/v1/channels', ['type' => 'instagram', 'page_id' => '777'])->assertCreated()->json('data.id');

        return [$fb, $ig];
    }

    private function fromMeta(array $payload, ?string $signature = null): TestResponse
    {
        $raw = json_encode($payload);

        return $this->outside()->call('POST', '/api/v1/webhooks/meta', [], [], [], ['HTTP_X_HUB_SIGNATURE_256' => $signature ?? 'sha256='.hash_hmac('sha256', $raw, 'test-app-secret'), 'CONTENT_TYPE' => 'application/json'], $raw);
    }

    private function fbComment(string $id, string $text, string $from = 'u1', string $name = 'Asha Rao', string $post = '777_1', string $page = '777'): array
    {
        return ['object' => 'page', 'entry' => [['id' => $page, 'time' => time(), 'changes' => [['field' => 'feed', 'value' => [
            'item' => 'comment', 'verb' => 'add', 'comment_id' => $id, 'post_id' => $post, 'parent_id' => $post, 'message' => $text, 'from' => ['id' => $from, 'name' => $name],
        ]]]]]];
    }

    private function igComment(string $id, string $text, string $from = 'igsid_1', string $username = 'asha.r', string $media = 'ig_m1'): array
    {
        return ['object' => 'instagram', 'entry' => [['id' => '888', 'time' => time(), 'changes' => [['field' => 'comments', 'value' => [
            'id' => $id, 'text' => $text, 'from' => ['id' => $from, 'username' => $username], 'media' => ['id' => $media, 'media_product_type' => 'REELS'],
        ]]]]]];
    }

    private function rule(array $over = []): array
    {
        return $this->api()->postJson('/api/v1/comment-automations', $over + [
            'name' => 'Price question', 'channel' => 'both', 'post_scope' => 'all', 'trigger_type' => 'keywords', 'keywords' => ['price', 'cost'], 'match_type' => 'contains',
            'like_comment' => true, 'public_reply' => true, 'public_replies' => ['Sent you a message, {name}!', 'Check your inbox'],
            'send_dm' => true, 'dm_text' => 'Hi {name}, our prices start at 10.', 'once_per_post' => true, 'cooldown_minutes' => 0,
        ])->assertCreated()->json('data');
    }

    private function sent(string $suffix): array
    {
        return array_values(array_filter($this->calls, fn ($c) => $c['method'] === 'POST' && str_ends_with($c['url'], $suffix)));
    }

    public function test_connecting_a_page_asks_for_comments_and_falls_back_without_the_permission(): void
    {
        $this->createTenant(connected: false);
        [$fb] = $this->connectPage();
        $this->assertStringContainsString('feed', $this->sent('/777/subscribed_apps')[0]['data']['subscribed_fields']);
        $this->api()->getJson('/api/v1/comment-automations/overview')->assertOk()
            ->assertJsonPath('data.channels.0.state', 'ready')->assertJsonPath('data.channels.1.state', 'ready')
            ->assertJsonPath('data.facebook_connected', true);

        // A Page whose token can't have comments still connects for messages, and shows "reconnect".
        $this->refuseFeed = true;
        $this->api()->deleteJson('/api/v1/channels/'.$fb)->assertOk();
        $this->api()->postJson('/api/v1/channels', ['type' => 'messenger', 'page_id' => '777'])->assertCreated();
        $last = $this->sent('/777/subscribed_apps');
        $this->assertSame('messages,messaging_postbacks,message_deliveries,message_reads', end($last)['data']['subscribed_fields']);
        $state = collect($this->api()->getJson('/api/v1/comment-automations/overview')->json('data.channels'))->firstWhere('platform', 'facebook');
        $this->assertSame('reconnect', $state['state']);

        // After allowing it, "Turn on comments" links the Page again with comments.
        $this->refuseFeed = false;
        $this->api()->postJson('/api/v1/comment-automations/channels/'.$state['id'].'/link')->assertOk()->assertJsonPath('data.state', 'ready');
    }

    public function test_missing_permissions_and_older_channels_show_what_to_do(): void
    {
        $this->createTenant(connected: false);
        [, $ig] = $this->connectPage();
        // Connected before Comment to DM existed: nothing says the Page was linked for comments.
        Tenant::run($this->business->id, fn () => ChannelConnection::find($ig)->forceFill(['details' => ['username' => 'myshop']])->save());
        $this->granted = array_values(array_diff($this->granted, ['pages_manage_engagement']));
        cache()->flush();
        $channels = collect($this->api()->getJson('/api/v1/comment-automations/overview')->assertOk()->json('data.channels'))->keyBy('platform');
        $this->assertSame('reconnect', $channels['facebook']['state']);
        $this->assertSame(['pages_manage_engagement'], $channels['facebook']['missing_permissions']);
        $this->assertSame('not_linked', $channels['instagram']['state']);

        $this->granted[] = 'pages_manage_engagement';
        $this->api()->postJson("/api/v1/comment-automations/channels/{$ig}/link")->assertOk()->assertJsonPath('data.state', 'ready');
        $url = $this->api()->postJson('/api/v1/connected-accounts/meta/start')->json('data.url');
        $this->assertStringContainsString('instagram_manage_comments', urldecode($url));
        $this->assertStringContainsString('pages_manage_engagement', urldecode($url));
    }

    public function test_keyword_comment_gets_a_like_rotating_public_replies_and_a_dm_in_the_inbox(): void
    {
        $this->createTenant(connected: false);
        $this->connectPage();
        $rule = $this->rule();

        $this->fromMeta($this->fbComment('c1', 'What is the PRICE?'), 'sha256=bad')->assertStatus(401);
        $this->assertSame(0, CommentEvent::withoutGlobalScopes()->count());

        $this->fromMeta($this->fbComment('c1', 'What is the PRICE?'))->assertOk();
        $this->fromMeta($this->fbComment('c2', 'cost please', 'u2', 'Ravi'))->assertOk();
        $this->fromMeta($this->fbComment('c3', 'how much does it cost', 'u3', 'Meera'))->assertOk();
        $this->fromMeta($this->fbComment('c4', 'Nice picture', 'u4', 'Zed'))->assertOk();

        $this->assertCount(3, $this->sent('/likes'));
        $replies = $this->sent('/comments');
        $this->assertSame(['Sent you a message, Asha Rao!', 'Check your inbox', 'Sent you a message, Meera!'], array_map(fn ($c) => $c['data']['message'], $replies));
        $this->assertStringEndsWith('/c1/comments', $replies[0]['url']);
        $dm = $this->sent('/777/messages')[0]['data'];
        $this->assertSame(['comment_id' => 'c1'], $dm['recipient']);
        $this->assertSame('Hi Asha Rao, our prices start at 10.', $dm['message']['text']);

        $chat = Conversation::withoutGlobalScopes()->with('contact')->where('channel', 'messenger')->whereHas('contact', fn ($q) => $q->withoutGlobalScopes()->where('name', 'Asha Rao'))->sole();
        $m = Message::withoutGlobalScopes()->where('conversation_id', $chat->id)->where('direction', 'outbound')->sole();
        $this->assertSame('Hi Asha Rao, our prices start at 10.', $m->text);
        $this->assertSame('c1', $m->payload['comment_dm']['comment_id']);

        // The person answers the private message: it joins the same chat.
        $this->fromMeta(['object' => 'page', 'entry' => [['id' => '777', 'messaging' => [['sender' => ['id' => 'psid_c1'], 'recipient' => ['id' => '777'], 'timestamp' => now()->getTimestampMs(), 'message' => ['mid' => 'in_1', 'text' => 'Thanks']]]]]])->assertOk();
        $this->assertSame(2, Message::withoutGlobalScopes()->where('conversation_id', $chat->id)->whereIn('direction', ['inbound', 'outbound'])->where('type', 'text')->count());

        $events = CommentEvent::withoutGlobalScopes()->get()->keyBy('comment_id');
        $this->assertSame('done', $events['c1']->status);
        $this->assertSame('no_match', $events['c4']->status);
        $this->assertSame($chat->id, $events['c1']->conversation_id);

        $stats = $this->api()->getJson('/api/v1/comment-automations/'.$rule['id'])->assertOk()->json('data.stats');
        $this->assertSame([3, 3, 3, 0], [$stats['hits'], $stats['replies_sent'], $stats['dms_sent'], $stats['dms_failed']]);
        $this->api()->getJson('/api/v1/comment-automations/overview')->assertJsonPath('data.totals.comments', 4)->assertJsonPath('data.totals.answered', 3)->assertJsonPath('data.totals.dms_sent', 3);
        $this->api()->getJson('/api/v1/comment-automations/activity?status=no_match')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.text', 'Nice picture');
        $this->api()->getJson('/api/v1/comment-automations/activity?rule_id='.$rule['id'])->assertJsonCount(3, 'data')->assertJsonPath('pagination.total', 3);
    }

    public function test_instagram_replies_without_a_like_and_exact_match(): void
    {
        $this->createTenant(connected: false);
        $this->connectPage();
        $this->rule(['channel' => 'instagram', 'keywords' => ['DEMO'], 'match_type' => 'exact', 'public_replies' => ['Check your DMs @{username}']]);

        $this->fromMeta($this->igComment('ig_c1', 'I want a demo please'))->assertOk();
        $this->assertCount(0, $this->sent('/replies'));
        $this->fromMeta($this->igComment('ig_c2', 'Demo!'))->assertOk();
        $this->assertCount(0, $this->sent('/likes'), 'Instagram comments are never liked');
        $this->assertSame('Check your DMs @asha.r', $this->sent('/ig_c2/replies')[0]['data']['message']);
        $this->assertSame(['comment_id' => 'ig_c2'], $this->sent('/777/messages')[0]['data']['recipient']);
        $chat = Conversation::withoutGlobalScopes()->where('channel', 'instagram')->sole();
        $this->assertSame('Hi asha.r, our prices start at 10.', $chat->last_message_preview);

        // Facebook Login payloads carry the comment as "comment_id" (Instagram Login ones as "id").
        $shaped = $this->igComment('', 'demo', 'igsid_2', 'ravi.k');
        $shaped['entry'][0]['changes'][0]['value']['comment_id'] = 'ig_c3';
        unset($shaped['entry'][0]['changes'][0]['value']['id']);
        $this->fromMeta($shaped)->assertOk();
        $this->assertSame('Check your DMs @ravi.k', $this->sent('/ig_c3/replies')[0]['data']['message']);

        // Facebook comments don't reach an Instagram-only rule.
        $this->fromMeta($this->fbComment('c9', 'demo'))->assertOk();
        $this->assertSame('no_match', CommentEvent::withoutGlobalScopes()->where('comment_id', 'c9')->value('status'));
    }

    public function test_once_per_person_per_post_cooldown_and_no_loops(): void
    {
        $this->createTenant(connected: false);
        $this->connectPage();
        $rule = $this->rule(['like_comment' => false, 'public_replies' => ['Thanks']]);

        $this->fromMeta($this->fbComment('c1', 'price?'));
        $this->fromMeta($this->fbComment('c1', 'price?')); // delivered again
        $this->fromMeta($this->fbComment('c2', 'price again?'));
        $this->assertCount(1, $this->sent('/777/messages'));
        $this->assertSame('skipped', CommentEvent::withoutGlobalScopes()->where('comment_id', 'c2')->value('status'));

        // Our own reply comes back as a comment of the Page; and a reply id we made is never answered.
        $this->fromMeta($this->fbComment('c3', 'price: Thanks', '777', 'My Shop'));
        $this->fromMeta($this->fbComment('reply_101', 'Thanks price', 'someone-else')); // the id Meta gave our public reply to c1
        $this->assertCount(1, $this->sent('/comments'));
        $this->assertSame(0, CommentEvent::withoutGlobalScopes()->whereIn('comment_id', ['c3', 'reply_101'])->count());

        // Other post: answered again unless a cooldown is set.
        $this->fromMeta($this->fbComment('c4', 'price', 'u1', 'Asha Rao', '777_2'));
        $this->assertCount(2, $this->sent('/777/messages'));
        $this->api()->patchJson('/api/v1/comment-automations/'.$rule['id'], ['cooldown_minutes' => 60])->assertOk()->assertJsonPath('data.cooldown_minutes', 60)->assertJsonPath('data.dm_text', 'Hi {name}, our prices start at 10.');
        $this->fromMeta($this->fbComment('c5', 'price', 'u1', 'Asha Rao', '777_3'));
        $this->assertCount(2, $this->sent('/777/messages'));
        $this->travel(61)->minutes();
        $this->fromMeta($this->fbComment('c6', 'price', 'u1', 'Asha Rao', '777_4'));
        $this->assertCount(3, $this->sent('/777/messages'));

        // Switched off: nothing is answered and nothing is stored.
        $this->api()->patchJson('/api/v1/comment-automations/'.$rule['id'], ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);
        $this->fromMeta($this->fbComment('c7', 'price', 'u9'));
        $this->assertSame(0, CommentEvent::withoutGlobalScopes()->where('comment_id', 'c7')->count());
    }

    public function test_chosen_posts_failed_dms_and_the_post_picker(): void
    {
        $this->createTenant(connected: false);
        [$fb] = $this->connectPage();
        $this->api()->getJson('/api/v1/comment-automations/posts?channel_connection_id='.$fb)->assertOk()->assertJsonPath('data.0.id', '777_1')->assertJsonPath('data.0.thumbnail_url', 'https://cdn.test/a.jpg');
        $this->api()->postJson('/api/v1/comment-automations', ['name' => 'x', 'channel' => 'both', 'post_scope' => 'selected', 'posts' => [['id' => '777_1']], 'trigger_type' => 'any', 'send_dm' => true, 'dm_text' => 'Hi'])
            ->assertStatus(422)->assertJsonValidationErrors('channel_connection_id');
        $this->api()->postJson('/api/v1/comment-automations', ['name' => 'x', 'channel' => 'facebook', 'post_scope' => 'all', 'trigger_type' => 'keywords', 'keywords' => [], 'send_dm' => false])
            ->assertStatus(422)->assertJsonValidationErrors(['keywords', 'send_dm']);
        $this->rule(['channel' => 'facebook', 'channel_connection_id' => $fb, 'post_scope' => 'selected', 'posts' => [['id' => '777_1', 'caption' => 'Launch']], 'trigger_type' => 'any', 'like_comment' => false, 'public_reply' => false]);

        $this->fromMeta($this->fbComment('c1', 'hello', 'u1', 'A', '777_9'));
        $this->assertSame('no_match', CommentEvent::withoutGlobalScopes()->where('comment_id', 'c1')->value('status'));
        $this->fromMeta($this->fbComment('fail_dm', 'hello', 'u2', 'B'));
        $e = CommentEvent::withoutGlobalScopes()->where('comment_id', 'fail_dm')->sole();
        $this->assertSame('failed', $e->status);
        $this->assertStringContainsString("can't be messaged", $e->actions['dm']['error']);
        $this->assertSame('error', collect($this->api()->getJson('/api/v1/comment-automations/overview')->json('data.channels'))->firstWhere('platform', 'facebook')['state']);
        $this->assertSame(1, CommentRule::withoutGlobalScopes()->sole()->dms_failed);
    }

    public function test_the_answer_to_the_dm_starts_the_chosen_flow(): void
    {
        $this->createTenant(connected: false);
        $this->connectPage();
        $flow = Tenant::run($this->business->id, function () {
            $flow = BotFlow::create(['name' => 'Lead flow', 'trigger_type' => 'keyword', 'is_active' => false]);
            BotNode::create(['flow_id' => $flow->id, 'node_type' => 'message', 'content_text' => 'Welcome to the lead flow', 'is_start_node' => true]);

            return $flow;
        });
        $this->rule(['like_comment' => false, 'public_reply' => false, 'follow_up' => 'flow', 'bot_flow_id' => $flow->id]);
        $this->fromMeta($this->fbComment('c1', 'price'));
        $this->assertSame('pending', CommentEvent::withoutGlobalScopes()->sole()->follow_up_status);

        $this->fromMeta(['object' => 'page', 'entry' => [['id' => '777', 'messaging' => [['sender' => ['id' => 'psid_c1'], 'recipient' => ['id' => '777'], 'timestamp' => now()->getTimestampMs(), 'message' => ['mid' => 'in_1', 'text' => 'yes']]]]]])->assertOk();
        $this->assertSame('started', CommentEvent::withoutGlobalScopes()->sole()->follow_up_status);
        $this->assertSame('Welcome to the lead flow', end($this->calls)['data']['message']['text'] ?? null);
    }

    public function test_ai_intent_rule_asks_the_ai(): void
    {
        $this->createTenant(connected: false);
        $this->connectPage();
        $asked = [];
        $this->app->instance(ClaudeClient::class, new class($asked) extends ClaudeClient
        {
            public function __construct(private array &$asked) {}

            public function isConfigured(): bool
            {
                return true;
            }

            public function complete(string $system, array $messages, int $maxTokens = 1024, ?float $temperature = null): string
            {
                $this->asked[] = $messages[0]['content'];

                return str_contains($messages[0]['content'], 'how much') ? 'YES' : 'NO';
            }
        });
        $this->rule(['trigger_type' => 'ai_intent', 'intent' => 'People asking about the price', 'keywords' => [], 'like_comment' => false, 'public_reply' => false]);
        $this->fromMeta($this->fbComment('c1', 'how much is this?'));
        $this->fromMeta($this->fbComment('c2', 'lovely colours', 'u2'));
        $this->assertCount(2, $asked);
        $this->assertStringContainsString('People asking about the price', $asked[0]);
        $this->assertSame(['done', 'no_match'], CommentEvent::withoutGlobalScopes()->orderBy('comment_id')->pluck('status')->all());
    }

    public function test_workspaces_are_kept_apart_and_roles_apply(): void
    {
        $this->createTenant(connected: false);
        $this->connectPage();
        $rule = $this->rule();
        $ownerToken = $this->token;

        // Another workspace with its own Page 999 and a rule.
        $this->outside()->createTenant(connected: false);
        $other = $this->business;
        Tenant::run($other->id, function () {
            $c = ChannelConnection::create(['type' => 'messenger', 'external_id' => '999', 'name' => 'Other', 'status' => ChannelConnection::CONNECTED,
                'credentials' => ['page_id' => '999', 'access_token' => 'OTHER'], 'details' => ['comments_subscribed' => true]]);
            CommentRule::create(['name' => 'Other rule', 'channel' => 'facebook', 'trigger_type' => 'any', 'send_dm' => true, 'dm_text' => 'Hello']);

            return $c;
        });
        $this->api()->getJson('/api/v1/comment-automations/'.$rule['id'])->assertNotFound();
        $this->api()->patchJson('/api/v1/comment-automations/'.$rule['id'], ['is_active' => false])->assertNotFound();
        $this->api()->deleteJson('/api/v1/comment-automations/'.$rule['id'])->assertNotFound();
        $this->api()->getJson('/api/v1/comment-automations')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Other rule');

        $this->fromMeta($this->fbComment('c1', 'price'));
        $this->fromMeta($this->fbComment('c2', 'anything', 'u5', 'Bo', '999_1', '999'));
        $this->assertSame([$this->business->id], CommentEvent::withoutGlobalScopes()->where('comment_id', 'c2')->pluck('business_id')->all());
        $first = Business::where('id', '!=', $other->id)->value('id');
        $this->assertSame([$first], CommentEvent::withoutGlobalScopes()->where('comment_id', 'c1')->pluck('business_id')->all());
        $this->assertSame(['comment_id' => 'c2'], $this->sent('/999/messages')[0]['data']['recipient']);

        // Someone without the automation role can't see the rules.
        $agent = User::create(['name' => 'Agent', 'email' => 'agent@example.com', 'password' => 'Password123', 'is_email_verified' => true]);
        BusinessUser::create(['business_id' => $first, 'user_id' => $agent->id, 'roles' => ['operator'], 'accepted_at' => now()]);
        $agent->update(['current_business_id' => $first]);
        $t = $agent->createToken('t');
        $t->accessToken->forceFill(['business_id' => $first])->save();
        $this->outside()->withHeaders(['Authorization' => 'Bearer '.$t->plainTextToken, 'Accept' => 'application/json'])->getJson('/api/v1/comment-automations')->assertForbidden();
        $this->outside()->withHeaders(['Authorization' => 'Bearer '.$ownerToken, 'Accept' => 'application/json'])->getJson('/api/v1/comment-automations')->assertOk()->assertJsonCount(1, 'data');
    }
}
