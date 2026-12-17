<?php

namespace App\Http\Controllers\Api\V1\AI;

use App\Exceptions\AiProviderKeyException;
use App\Exceptions\ServiceUnavailableException;
use App\Http\Controllers\Controller;
use App\Models\CopilotThread;
use App\Services\AI\AiAgentException;
use App\Services\AI\ClaudeClient;
use App\Services\AI\CopilotService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/** /copilot — the signed-in person's own chats with the assistant. */
class CopilotController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $threads = $this->mine($request)->orderByDesc('last_message_at')->limit(50)->get();

        return ApiResponse::success($threads->map(fn (CopilotThread $t) => $this->summary($t))->all());
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return ApiResponse::success($this->format($this->mine($request)->with('messages')->findOrFail($id)));
    }

    public function ask(Request $request, CopilotService $copilot, ClaudeClient $claude): JsonResponse
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'max:'.CopilotService::MAX_MESSAGE, 'regex:/\S/'],
            'thread_id' => ['nullable', 'uuid'],
        ]);
        if (! $claude->for('copilot')->isConfigured()) {
            return ApiResponse::error('AI is not configured on the server.', 501);
        }
        $thread = empty($data['thread_id']) ? null : $this->mine($request)->findOrFail($data['thread_id']);

        try {
            $thread = $copilot->ask($request->user(), (array) $request->attributes->get('roles', []), trim($data['message']), $thread);
        } catch (AiAgentException|AiProviderKeyException $e) {
            // The workspace's own AI key failed: say why, so an admin can fix it.
            return ApiResponse::error($e->getMessage(), $e->status);
        } catch (ServiceUnavailableException $e) {
            Log::warning('[copilot] request failed', ['error' => $e->getMessage()]);

            return ApiResponse::error('The assistant is not reachable right now. Please try again in a moment.', 502);
        }

        return ApiResponse::success($this->format($thread), 'Answered');
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $this->mine($request)->findOrFail($id)->delete();

        return ApiResponse::success(null, 'Chat deleted');
    }

    private function mine(Request $request)
    {
        return CopilotThread::query()->where('user_id', $request->user()->id);
    }

    private function summary(CopilotThread $t): array
    {
        return ['id' => $t->id, 'title' => $t->title, 'last_message_at' => $t->last_message_at?->toIso8601String()];
    }

    private function format(CopilotThread $t): array
    {
        return $this->summary($t) + ['messages' => $t->messages->map(fn ($m) => [
            'id' => $m->id,
            'role' => $m->role,
            'content' => $m->content,
            'links' => $m->data['links'] ?? [],
            'chatbot' => $m->data['chatbot'] ?? null,
            'created_at' => $m->created_at?->toIso8601String(),
        ])->all()];
    }
}
