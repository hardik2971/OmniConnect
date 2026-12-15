<?php

namespace App\Http\Controllers\Api\V1\Inbox;

use App\Http\Controllers\Controller;
use App\Models\ChatWidget;
use App\Models\ChatWidgetVisitor;
use App\Services\Inbox\WidgetChatService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** The public side of the website chat widget. Every answer is limited to the visitor's own chat. */
class WidgetChatController extends Controller
{
    public function __construct(private WidgetChatService $chat) {}

    public function config(Request $request, string $key): JsonResponse
    {
        return $this->widget($request, $key, fn (ChatWidget $w) => ApiResponse::success($this->chat->publicConfig($w)));
    }

    /** A new visitor; called when the chat window is opened for the first time. */
    public function session(Request $request, string $key): JsonResponse
    {
        $data = $request->validate(['page_url' => 'nullable|string|max:1024']);

        return $this->widget($request, $key, function (ChatWidget $w) use ($data) {
            $token = Str::random(48);
            ChatWidgetVisitor::create([
                'chat_widget_id' => $w->id, 'token_hash' => hash('sha256', $token), 'page_url' => $this->page($data['page_url'] ?? null), 'last_seen_at' => now(),
            ]);

            return ApiResponse::created(['token' => $token]);
        });
    }

    public function profile(Request $request, string $key): JsonResponse
    {
        $data = $request->validate(['name' => 'nullable|string|max:100', 'email' => 'nullable|email|max:255', 'phone' => ['nullable', 'string', 'max:32', 'regex:/^[0-9+() .-]{6,32}$/']]);

        return $this->visitor($request, $key, function (ChatWidget $w, ChatWidgetVisitor $v) use ($data) {
            $this->chat->saveProfile($v, $data);

            return ApiResponse::success($this->chat->profile($v), 'Saved');
        });
    }

    public function messages(Request $request, string $key): JsonResponse
    {
        $data = $request->validate(['after' => 'nullable|uuid', 'seen' => 'nullable|boolean']);

        return $this->visitor($request, $key, fn (ChatWidget $w, ChatWidgetVisitor $v) => ApiResponse::success(
            $this->chat->thread($v, $data['after'] ?? null, (bool) ($data['seen'] ?? false))));
    }

    public function send(Request $request, string $key): JsonResponse
    {
        $data = $request->validate([
            'text' => 'required_without:option|nullable|string|max:4000',
            'option' => 'nullable|array',
            'option.id' => 'required_with:option|string|max:256',
            'option.title' => 'required_with:option|string|max:100',
            'client_message_id' => 'nullable|string|max:40',
            'page_url' => 'nullable|string|max:1024',
        ]);

        return $this->visitor($request, $key, function (ChatWidget $w, ChatWidgetVisitor $v) use ($data) {
            $v->page_url = $this->page($data['page_url'] ?? null) ?? $v->page_url;

            return ApiResponse::created($this->chat->receive($w, $v, $data), 'Message sent');
        });
    }

    public function upload(Request $request, string $key): JsonResponse
    {
        $request->validate(['file' => 'required|file|max:10240', 'client_message_id' => 'nullable|string|max:40']);

        return $this->visitor($request, $key, function (ChatWidget $w, ChatWidgetVisitor $v) use ($request) {
            if (! $w->options()['allow_files']) {
                return ApiResponse::error('Files are turned off in this chat.', 403);
            }

            return ApiResponse::created($this->chat->receiveFile($w, $v, $request->file('file'), $request->input('client_message_id')), 'File sent');
        });
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function widget(Request $request, string $key, callable $next): JsonResponse
    {
        $widget = ChatWidget::withoutGlobalScope('business')->where('public_key', $key)->where('is_active', true)->first();
        if (! $widget) {
            return ApiResponse::error('This chat is not available.', 404);
        }
        if (! $widget->allowsOrigin($request->header('Origin'))) {
            return ApiResponse::error('This chat is not set up for this website.', 403);
        }

        return Tenant::run($widget->business_id, fn () => $next($widget));
    }

    private function visitor(Request $request, string $key, callable $next): JsonResponse
    {
        return $this->widget($request, $key, function (ChatWidget $w) use ($request, $next) {
            $token = (string) $request->header('X-Visitor-Token');
            $visitor = $token === '' ? null : ChatWidgetVisitor::where('chat_widget_id', $w->id)->where('token_hash', hash('sha256', $token))->first();

            return $visitor ? $next($w, $visitor) : ApiResponse::error('This chat session has ended. Reload the page to start again.', 401);
        });
    }

    /** Only the address of the page: query strings can hold private data. */
    private function page(?string $url): ?string
    {
        return $url && preg_match('#^https?://#i', $url) ? mb_substr(strtok($url, '?#'), 0, 1024) : null;
    }
}
