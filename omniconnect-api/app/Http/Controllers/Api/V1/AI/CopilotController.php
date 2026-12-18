<?php

namespace App\Http\Controllers\Api\V1\AI;

use App\Exceptions\AiProviderKeyException;
use App\Exceptions\ServiceUnavailableException;
use App\Http\Controllers\Controller;
use App\Models\CopilotAction;
use App\Models\CopilotThread;
use App\Services\AI\AiAgentException;
use App\Services\AI\ClaudeClient;
use App\Services\AI\Copilot\CopilotActionException;
use App\Services\AI\Copilot\CopilotActionRunner;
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
        return ApiResponse::success($this->format($this->mine($request)->with('messages.actions')->findOrFail($id)));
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

    /** Carries out a suggested change. Pressing it again gives back the first result. */
    public function confirm(Request $request, CopilotActionRunner $runner, string $id): JsonResponse
    {
        try {
            $action = $runner->confirm($this->myAction($request, $id), $request->user(), (array) $request->attributes->get('roles', []));
        } catch (CopilotActionException $e) {
            return ApiResponse::error($e->getMessage(), $e->status);
        }

        return ApiResponse::success(CopilotActionRunner::format($action), $action->status === CopilotAction::CONFIRMED ? 'Done' : ($action->error ?? 'Not done'));
    }

    public function cancel(Request $request, CopilotActionRunner $runner, string $id): JsonResponse
    {
        return ApiResponse::success(CopilotActionRunner::format($runner->cancel($this->myAction($request, $id))), 'Cancelled');
    }

    /** Only the person the change was suggested to can answer it (their chats are private). */
    private function myAction(Request $request, string $id): CopilotAction
    {
        return CopilotAction::query()->where('user_id', $request->user()->id)->findOrFail($id);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $thread = $this->mine($request)->findOrFail($id);
        // The record of what was done stays; what was only suggested can no longer be confirmed.
        CopilotAction::query()->where('copilot_thread_id', $thread->id)->where('status', CopilotAction::PROPOSED)
            ->update(['status' => CopilotAction::CANCELLED, 'decided_at' => now()]);
        $thread->delete();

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
            'actions' => $m->relationLoaded('actions') ? $m->actions->map(fn (CopilotAction $a) => CopilotActionRunner::format($a))->all() : [],
            'created_at' => $m->created_at?->toIso8601String(),
        ])->all()];
    }
}
