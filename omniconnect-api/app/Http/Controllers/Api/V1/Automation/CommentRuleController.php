<?php

namespace App\Http\Controllers\Api\V1\Automation;

use App\Exceptions\WhatsAppException;
use App\Http\Controllers\Controller;
use App\Models\ChannelConnection;
use App\Models\CommentEvent;
use App\Models\CommentRule;
use App\Models\Conversation;
use App\Services\Social\Comments\CommentRuleService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** /comment-automations: Comment to DM rules for Facebook Pages and Instagram accounts. */
class CommentRuleController extends Controller
{
    public function __construct(private CommentRuleService $rules) {}

    public function index(Request $request): JsonResponse
    {
        $q = $request->validate(['search' => 'nullable|string|max:100', 'channel' => 'nullable|in:facebook,instagram', 'status' => 'nullable|in:active,paused']);

        return ApiResponse::success($this->rules->list($q));
    }

    public function overview(): JsonResponse
    {
        return ApiResponse::success($this->rules->overview());
    }

    public function show(string $id): JsonResponse
    {
        return ApiResponse::success($this->rules->format(CommentRule::with('connection')->findOrFail($id)));
    }

    public function store(Request $request): JsonResponse
    {
        return ApiResponse::created($this->rules->format($this->rules->save(null, $this->validated($request->all()), $request->user())), 'Rule created');
    }

    /** A partial body (for example only is_active) keeps the other saved values. */
    public function update(Request $request, string $id): JsonResponse
    {
        $rule = CommentRule::with('connection')->findOrFail($id);
        $data = $this->validated(array_merge($this->rules->format($rule), $request->all()));

        return ApiResponse::success($this->rules->format($this->rules->save($rule, $data, $request->user())), 'Saved');
    }

    public function destroy(string $id): JsonResponse
    {
        CommentRule::findOrFail($id)->delete();

        return ApiResponse::success(null, 'Rule deleted');
    }

    public function activity(Request $request): JsonResponse
    {
        $q = $request->validate(['rule_id' => 'nullable|uuid', 'status' => 'nullable|in:done,partial,failed,no_match,skipped', 'per_page' => 'nullable|integer|min:1|max:100']);
        $page = CommentEvent::with(['rule', 'connection'])
            ->when($q['rule_id'] ?? null, fn ($x, $id) => $x->where('comment_rule_id', $id))
            ->when($q['status'] ?? null, fn ($x, $s) => $x->where('status', $s))
            ->latest()->paginate((int) ($q['per_page'] ?? 25));

        return ApiResponse::paginated($page, 'OK', fn ($e) => $this->rules->formatEvent($e));
    }

    public function posts(Request $request): JsonResponse
    {
        $q = $request->validate(['channel_connection_id' => 'required|uuid']);

        return ApiResponse::success($this->rules->posts($this->connection($q['channel_connection_id'])));
    }

    /** A post, reel or boosted-ad post typed in by hand, checked to belong to the chosen Page or Instagram account. */
    public function lookupPost(Request $request): JsonResponse
    {
        $q = $request->validate(['channel_connection_id' => 'required|uuid', 'post_id' => ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9_]+$/']],
            ['post_id.regex' => 'A post ID has only letters, numbers and underscores.']);
        try {
            $post = $this->rules->findPost($this->connection($q['channel_connection_id']), $q['post_id']);
        } catch (WhatsAppException $e) {
            return ApiResponse::error($e->getMessage(), $e->status === 502 ? 502 : 422);
        }
        if (! $post) {
            return ApiResponse::error('No post with this ID was found on this account. Check the ID and that the post belongs to it.', 422, ['errors' => ['post_id' => ['No post with this ID was found on this account.']]]);
        }

        return ApiResponse::success($post);
    }

    public function link(string $id): JsonResponse
    {
        try {
            return ApiResponse::success($this->rules->link($this->connection($id)), 'Comments turned on');
        } catch (WhatsAppException $e) {
            return ApiResponse::error($e->getMessage(), $e->status === 502 ? 502 : 422);
        }
    }

    private function connection(string $id): ChannelConnection
    {
        return ChannelConnection::where('status', ChannelConnection::CONNECTED)->whereIn('type', [Conversation::MESSENGER, Conversation::INSTAGRAM])->findOrFail($id);
    }

    private function validated(array $input): array
    {
        $tenant = fn (string $table) => Rule::exists($table, 'id')->where('business_id', Tenant::idOrFail());

        return validator($input, [
            'name' => 'required|string|max:150',
            'channel' => ['required', Rule::in(CommentRule::CHANNELS)],
            'channel_connection_id' => ['nullable', 'uuid', $tenant('channel_connections')->where('status', ChannelConnection::CONNECTED)->whereIn('type', [Conversation::MESSENGER, Conversation::INSTAGRAM])],
            'post_scope' => 'required|in:all,selected',
            'posts' => 'nullable|array|max:50',
            'posts.*.id' => 'required|string|max:120',
            'posts.*.caption' => 'nullable|string|max:300',
            'posts.*.thumbnail_url' => 'nullable|string|max:2000',
            'posts.*.permalink' => 'nullable|string|max:2000',
            'trigger_type' => ['required', Rule::in(CommentRule::TRIGGERS)],
            'keywords' => 'nullable|array|max:50',
            'keywords.*' => 'nullable|string|max:100',
            'match_type' => 'nullable|in:contains,exact',
            'intent' => 'nullable|string|max:500',
            'like_comment' => 'boolean',
            'public_reply' => 'boolean',
            'public_replies' => 'nullable|array|max:10',
            'public_replies.*' => 'nullable|string|max:1000',
            'send_dm' => 'boolean',
            'dm_text' => 'nullable|string|max:1000',
            'follow_up' => ['nullable', Rule::in(CommentRule::FOLLOW_UPS)],
            'bot_flow_id' => ['nullable', 'uuid', $tenant('bot_flows')],
            'ai_chatbot_id' => ['nullable', 'uuid', $tenant('ai_chatbots')],
            'once_per_post' => 'boolean',
            'cooldown_minutes' => 'nullable|integer|min:0|max:10080',
            'is_active' => 'boolean',
        ])->validate();
    }
}
