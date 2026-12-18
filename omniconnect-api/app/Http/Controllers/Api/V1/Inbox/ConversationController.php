<?php

namespace App\Http\Controllers\Api\V1\Inbox;

use App\Events\Realtime\Typing;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationNote;
use App\Models\Message;
use App\Models\MessageTemplate;
use App\Models\TeamInboxSetting;
use App\Services\AI\AiAgentException;
use App\Services\AI\AiAgentService;
use App\Services\AI\ClaudeClient;
use App\Services\Calling\CallService;
use App\Services\Contacts\ContactService;
use App\Services\Inbox\ChannelAccess;
use App\Services\Inbox\ConversationService;
use App\Services\Inbox\MessageFormatter;
use App\Services\Inbox\NewChatService;
use App\Services\Inbox\OutboundMessageService;
use App\Services\Inbox\TemplateParams;
use App\Services\WhatsApp\WhatsAppCloudService;
use App\Support\ApiResponse;
use App\Support\Phone;
use App\Support\Realtime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** /conversations — the team inbox. */
class ConversationController extends Controller
{
    public function __construct(
        private ConversationService $conversations,
        private ChannelAccess $access,
        private NewChatService $newChats,
    ) {}

    public function summary(Request $request): JsonResponse
    {
        return ApiResponse::success($this->conversations->summary($request->user()));
    }

    public function index(Request $request): JsonResponse
    {
        $q = $request->validate([
            'status' => ['nullable', 'string', 'max:100', 'regex:/^(all|open|pending|solved|unread|blocked)(,(open|pending|solved))*$/'],
            'folder' => 'nullable|in:all,unassigned,assigned,mine,me,assigned_to_me,team,teams,my_team,favorites,favorite,starred,bot,human,unread,expired',
            'filter' => 'nullable|string|max:200',
            'tag' => 'nullable|string|max:100',
            'team_id' => 'nullable|uuid',
            'assignee_id' => 'nullable|uuid',
            'channel' => ['nullable', 'string', Rule::in([...array_keys(Conversation::CHANNELS), 'all', 'calls'])],
            'search' => 'nullable|string|max:100',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100',
            'cursor' => 'nullable|string|max:512', // pagination.next_cursor of the page before
        ]);
        $user = $request->user();
        [$page, $next] = $this->conversations->page($q, $user);

        return ApiResponse::paginated($page, 'OK',
            fn (Conversation $c) => $this->conversations->format($c, $user, $c->pinned_at !== null), ['next_cursor' => $next]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return ApiResponse::success($this->conversations->format($this->find($id), $request->user(), null, true));
    }

    /**
     * Starts (or opens) the chat with a contact. WhatsApp (default): optionally sends an opening template.
     * Another channel (connection_id): optionally sends a first text (see NewChatService for who can be reached).
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'connection_id' => 'nullable|uuid',
            'contact_id' => 'required_without_all:contact_no,email|nullable|uuid',
            'contact_no' => 'required_without_all:contact_id,email|nullable|string|max:32',
            'email' => 'nullable|email|max:191', // email channel: a new address
            'subject' => 'nullable|string|max:255', // email channel: subject of the first email
            'country_code' => 'nullable|string|max:6',
            'name' => 'nullable|string|max:255',
            'text' => 'nullable|string|max:4096',
            'template' => 'nullable|array',
            'template.name' => 'required_with:template|string|max:512',
            'template.language' => 'nullable|string|max:10',
            'template.variables' => 'nullable|array',
        ]);
        $user = $request->user();
        if (! empty($data['connection_id'])) {
            [$conversation, $message] = $this->newChats->start($user, $data['connection_id'], $data);

            return $this->started($conversation, $message, $user);
        }
        $keys = $this->access->restriction($user);
        if ($keys !== null && ! in_array(ChannelAccess::WHATSAPP, $keys, true)) {
            return ApiResponse::error('You don\'t have access to WhatsApp chats.', 403);
        }
        if (empty($data['contact_id']) && empty($data['contact_no'])) {
            throw ValidationException::withMessages(['contact_no' => 'Choose a contact or enter a WhatsApp number.']);
        }
        $contact = ! empty($data['contact_id'])
            ? Contact::findOrFail($data['contact_id'])
            : (Contact::where('wa_id', Phone::parse($data['contact_no'], $data['country_code'] ?? null)['wa_id'])->first()
                ?? app(ContactService::class)->create(['contact_no' => $data['contact_no'], 'country_code' => $data['country_code'] ?? null, 'name' => $data['name'] ?? null], $user));

        $conversation = $this->conversations->findOrCreateForContact($contact);
        if (! $contact->wa_id && $conversation->isWhatsapp()) {
            throw ValidationException::withMessages(['contact_id' => 'This contact has no WhatsApp number. Add one first.']);
        }
        if (! $this->access->canAccess($user, $conversation)) {
            return ApiResponse::error('You don\'t have access to this contact\'s channel.', 403);
        }
        $message = null;
        if (! empty($data['template'])) {
            $template = MessageTemplate::where('name', $data['template']['name'])
                ->when(! empty($data['template']['language']), fn ($q) => $q->where('language', $data['template']['language']))->firstOrFail();
            $components = app(TemplateParams::class)->build($template, $data['template']['variables'] ?? [], $contact);
            $message = app(OutboundMessageService::class)->sendTemplate($conversation, $template, $components, $user);
            $this->conversations->claimForSender($conversation->fresh(), $user);
        }

        return $this->started($conversation, $message, $user);
    }

    /** GET /conversations/channels — where this member can start a chat. */
    public function channels(Request $request): JsonResponse
    {
        return ApiResponse::success($this->newChats->channels($request->user()));
    }

    /** GET /conversations/channel-contacts?connection_id= — contacts who wrote to that connection (the only ones it can reach). */
    public function channelContacts(Request $request): JsonResponse
    {
        $data = $request->validate(['connection_id' => 'required|uuid', 'search' => 'nullable|string|max:100', 'per_page' => 'nullable|integer|min:1|max:50']);
        $user = $request->user();
        $mask = $this->conversations->shouldMaskPhones($user, true);
        $rows = $this->newChats->reachableContacts($user, $data['connection_id'], $data['search'] ?? null, (int) ($data['per_page'] ?? 20))
            ->map(fn (Contact $c) => ['id' => $c->id, 'name' => $c->name, 'phone' => $c->plusNumber($mask), 'email' => $c->email, 'is_blocked' => (bool) $c->is_blocked])
            ->values();

        return ApiResponse::success($rows);
    }

    private function started(Conversation $conversation, ?Message $message, $user): JsonResponse
    {
        $payload = $this->conversations->format($conversation->fresh(), $user, null, true);
        if ($message) {
            $payload['message'] = app(MessageFormatter::class)->formatOne($message);
        }

        return ApiResponse::created($payload);
    }

    /** A conversation this member may open (404 otherwise, as if it did not exist). */
    private function find(string $id, array $with = []): Conversation
    {
        return Conversation::with($with)->accessibleBy(request()->user())->findOrFail($id);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'status' => 'sometimes|in:open,pending,solved',
            'is_favorite' => 'sometimes|boolean',
            'is_bot_active' => 'sometimes|boolean',
            'ai_agent_active' => 'sometimes|boolean',
            'ai_chatbot_id' => 'sometimes|nullable|uuid',
        ]);
        $c = $this->find($id);
        $changesAgent = array_key_exists('ai_chatbot_id', $data) && $data['ai_chatbot_id'] !== $c->ai_chatbot_id;
        if (($data['ai_agent_active'] ?? false) && (! $c->ai_agent_active || $changesAgent)) {
            try {
                app(AiAgentService::class)->takeOver($c, array_key_exists('ai_chatbot_id', $data) ? $data['ai_chatbot_id'] : $c->ai_chatbot_id);
            } catch (AiAgentException $e) {
                return ApiResponse::error($e->getMessage(), $e->status);
            }
            unset($data['ai_agent_active'], $data['is_bot_active']);
        }
        $c = $this->conversations->patch($c, $data, $request->user());

        return ApiResponse::success($this->conversations->format($c->fresh(), $request->user()), 'Updated');
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $this->conversations->delete($this->find($id), $request->user());

        return ApiResponse::success(null, 'Chat deleted');
    }

    public function transcript(Request $request, string $id): Response
    {
        [$filename, $content] = $this->conversations->transcript($this->find($id, ['contact']), $request->user());

        return response($content, 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    public function read(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['up_to_message_id' => 'nullable|uuid']);
        $c = $this->find($id);
        $result = $this->conversations->markRead($c, $data['up_to_message_id'] ?? null);

        // Blue ticks for the customer (best effort; never blocks the UI).
        $latest = Message::where('conversation_id', $c->id)->where('direction', 'inbound')->whereNotNull('wamid')->latest('created_at')->first();
        $business = Business::find($c->business_id);
        if ($latest && $c->isWhatsapp() && $business?->phone_number_id && $business->access_token && $latest->created_at->gt(now()->subDays(30))) {
            try {
                app(WhatsAppCloudService::class)->markRead($business, $latest->wamid);
            } catch (\Throwable $e) {
                Log::info('Read receipt failed', ['error' => $e->getMessage()]);
            }
        }

        return ApiResponse::success($result, 'Marked as read');
    }

    public function unread(string $id): JsonResponse
    {
        return ApiResponse::success($this->conversations->markUnread($this->find($id)), 'Marked as unread');
    }

    public function setTags(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['tags' => 'present|array|max:50', 'tags.*' => 'string|max:100']);
        $c = $this->conversations->replaceTags($this->find($id), $data['tags'], $request->user());

        return ApiResponse::success($this->conversations->format($c->fresh(), $request->user()), 'Tags updated');
    }

    public function removeTag(Request $request, string $id, string $tag): JsonResponse
    {
        $c = $this->conversations->removeTag($this->find($id), urldecode($tag));

        return ApiResponse::success($this->conversations->format($c->fresh(), $request->user()), 'Tag removed');
    }

    public function assign(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'assignee_id' => [$request->has('is_bot') ? 'sometimes' : 'present', 'nullable', 'uuid'], // null = unassign
            'team_id' => 'nullable|uuid',
            'team_ids' => 'nullable|array|max:20',
            'team_ids.*' => 'uuid',
            'is_bot' => 'nullable|boolean',
            'note' => 'nullable|string|max:2000',
        ]);
        $teamIds = array_key_exists('team_ids', $data) ? ($data['team_ids'] ?? []) : (array_key_exists('team_id', $data) ? array_filter([$data['team_id']]) : null);
        $c = $this->find($id);
        $c = $this->conversations->assign($c, $data['assignee_id'] ?? null, $teamIds, isset($data['is_bot']) ? (bool) $data['is_bot'] : null, $request->user());
        if (! empty($data['note'])) {
            ConversationNote::create(['conversation_id' => $c->id, 'user_id' => $request->user()->id, 'body' => $data['note']]);
        }

        return ApiResponse::success($this->conversations->format($c->fresh(), $request->user()), 'Assigned');
    }

    public function pin(Request $request, string $id): JsonResponse
    {
        $this->conversations->pin($this->find($id), $request->user());

        return ApiResponse::success(['is_pinned' => true], 'Pinned');
    }

    public function unpin(Request $request, string $id): JsonResponse
    {
        $this->conversations->unpin($this->find($id), $request->user());

        return ApiResponse::success(['is_pinned' => false], 'Unpinned');
    }

    public function block(Request $request, string $id): JsonResponse
    {
        $c = $this->conversations->setBlocked($this->find($id, ['contact']), true);

        return ApiResponse::success($this->conversations->format($c->fresh(), $request->user()), 'Contact blocked');
    }

    public function unblock(Request $request, string $id): JsonResponse
    {
        $c = $this->conversations->setBlocked($this->find($id, ['contact']), false);

        return ApiResponse::success($this->conversations->format($c->fresh(), $request->user()), 'Contact unblocked');
    }

    public function call(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['sdp' => 'nullable|string|max:20000']);
        $c = $this->find($id, ['contact']);
        $result = app(CallService::class)->initiate(Business::findOrFail($c->business_id), $c->contact, $data['sdp'] ?? null, $request->user());

        return ApiResponse::success($result, $result['permission_requested'] ? $result['message'] : 'Calling');
    }

    /** Agent typing: broadcast to teammates; when enabled, also shows WhatsApp's typing indicator to the customer. */
    public function typing(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['is_typing' => 'nullable|boolean']);
        $c = $this->find($id);
        $user = $request->user();
        $typing = (bool) ($data['is_typing'] ?? true);
        Realtime::emit(new Typing($c->business_id, [
            'conversation_id' => $c->id, 'user_id' => $user->id, 'user_name' => $user->name, 'is_typing' => $typing,
        ]));

        $customerIndicator = false;
        if ($typing && $c->isWhatsapp() && TeamInboxSetting::where('user_id', $user->id)->value('show_typing_indicator') && $c->isWindowOpen()) {
            $latest = Message::where('conversation_id', $c->id)->where('direction', 'inbound')->whereNotNull('wamid')->latest('created_at')->first();
            $business = Business::find($c->business_id);
            if ($latest && $business?->phone_number_id && $business->access_token) {
                try {
                    app(WhatsAppCloudService::class)->markRead($business, $latest->wamid, true);
                    $customerIndicator = true;
                } catch (\Throwable $e) {
                    Log::info('Typing indicator failed', ['error' => $e->getMessage()]);
                }
            }
        }

        return ApiResponse::success(['broadcast' => true, 'customer_indicator' => $customerIndicator]);
    }

    public function aiSummary(Request $request, string $id): JsonResponse
    {
        $c = $this->find($id);
        $count = Message::visibleIn($c)->where('type', '!=', 'system')->count();
        if ($c->ai_summary) {
            return ApiResponse::success([
                'summary' => $c->ai_summary,
                'generated_at' => $c->ai_summary_generated_at?->toIso8601String(),
                'message_count' => (int) $c->ai_summary_message_count,
                'stale' => $count > (int) $c->ai_summary_message_count,
            ]);
        }

        return $this->generateSummary($c, $count);
    }

    public function regenerateAiSummary(string $id): JsonResponse
    {
        $c = $this->find($id);

        return $this->generateSummary($c, Message::visibleIn($c)->where('type', '!=', 'system')->count());
    }

    private function generateSummary(Conversation $c, int $count): JsonResponse
    {
        if ($count === 0) {
            return ApiResponse::success(['summary' => 'No messages yet.', 'generated_at' => null, 'message_count' => 0, 'stale' => false]);
        }
        $c->loadMissing('contact');
        $customer = $c->contact?->name ?: 'Customer';
        $lines = Message::visibleIn($c)->where('type', '!=', 'system')->latest('created_at')->limit(150)->get()->reverse()
            ->map(fn (Message $m) => '['.$m->created_at?->format('Y-m-d H:i').'] '.($m->direction === 'inbound' ? $customer : 'Business').': '
                .(trim((string) $m->text) !== '' ? mb_substr(preg_replace('/\s+/', ' ', $m->text), 0, 600) : '['.$m->type.']'))
            ->implode("\n");

        $summary = app(ClaudeClient::class)->for('inbox')->complete(
            'You summarise customer-support conversations for the business\'s support agents. '
            .'Write 3-6 short bullet points: what the customer wants, what has been done or promised, open questions, and the next step. '
            .'Be factual, do not invent details, and reply in the language most used in the conversation.',
            [['role' => 'user', 'content' => "Conversation transcript:\n\n".$lines]],
            600,
        );
        $c->forceFill(['ai_summary' => trim($summary), 'ai_summary_generated_at' => now(), 'ai_summary_message_count' => $count])->save();

        return ApiResponse::success([
            'summary' => $c->ai_summary,
            'generated_at' => $c->ai_summary_generated_at->toIso8601String(),
            'message_count' => $count,
            'stale' => false,
        ]);
    }
}
