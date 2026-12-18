<?php

namespace App\Services\AI\Copilot;

use App\Models\CopilotAction;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * Confirm and Cancel for suggested changes. Confirming twice does the change once: the first press claims the
 * suggestion (proposed → running in one conditional update) and later presses get the stored result.
 */
class CopilotActionRunner
{
    public function __construct(private CopilotActions $actions) {}

    /** @param  string[]  $roles  the person's roles now (not when it was suggested) */
    public function confirm(CopilotAction $action, User $user, array $roles): CopilotAction
    {
        $this->expire($action);
        if ($action->status !== CopilotAction::PROPOSED) {
            return $this->settled($action);
        }
        if (! CopilotActions::allows($roles, $action->type)) {
            throw new CopilotActionException('Your role can\'t do this. Ask an owner or administrator.', 403);
        }

        $claimed = CopilotAction::query()->whereKey($action->id)->where('status', CopilotAction::PROPOSED)
            ->where('expires_at', '>', now())->update(['status' => CopilotAction::RUNNING, 'updated_at' => now()]);
        if (! $claimed) {
            return $this->settled($action->refresh());
        }

        try {
            // Checked again: the chats, rules or roles may have changed since it was suggested.
            $prepared = $this->actions->prepare($action->type, $action->params, $user, $roles);
            $result = $this->actions->run($action->type, $prepared['params'], $user);
            $action->forceFill(['status' => CopilotAction::CONFIRMED, 'result' => mb_substr($result, 0, 500), 'decided_at' => now()])->save();
        } catch (CopilotActionException $e) {
            $this->fail($action, $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('[copilot] action failed', ['action_id' => $action->id, 'type' => $action->type, 'error' => $e->getMessage()]);
            $this->fail($action, 'This could not be done. Nothing else was changed; try it from its page.');
        }

        Log::info('[copilot] action confirmed', [
            'action_id' => $action->id, 'business_id' => $action->business_id, 'user_id' => $user->id, 'type' => $action->type,
            'params' => $action->params, 'status' => $action->status, 'result' => $action->result ?? $action->error,
        ]);

        return $action;
    }

    public function cancel(CopilotAction $action): CopilotAction
    {
        $this->expire($action);
        CopilotAction::query()->whereKey($action->id)->where('status', CopilotAction::PROPOSED)
            ->update(['status' => CopilotAction::CANCELLED, 'decided_at' => now(), 'updated_at' => now()]);

        return $action->refresh();
    }

    /** A suggestion that was never answered is closed for good once its time is up. */
    private function expire(CopilotAction $action): void
    {
        if ($action->status === CopilotAction::PROPOSED && $action->expires_at->isPast()) {
            CopilotAction::query()->whereKey($action->id)->where('status', CopilotAction::PROPOSED)
                ->update(['status' => CopilotAction::EXPIRED, 'updated_at' => now()]);
            $action->refresh();
        }
    }

    /** Already answered: done or failed gives back what happened; anything else can't be confirmed. */
    private function settled(CopilotAction $action): CopilotAction
    {
        return match ($action->status) {
            CopilotAction::CONFIRMED, CopilotAction::FAILED => $action,
            CopilotAction::RUNNING => throw new CopilotActionException('This is being done right now.', 409),
            CopilotAction::CANCELLED => throw new CopilotActionException('This suggestion was cancelled. Ask the assistant again.', 409),
            default => throw new CopilotActionException('This suggestion has expired. Ask the assistant again.', 409),
        };
    }

    private function fail(CopilotAction $action, string $error): void
    {
        $action->forceFill(['status' => CopilotAction::FAILED, 'error' => mb_substr($error, 0, 500), 'decided_at' => now()])->save();
    }

    public static function format(CopilotAction $a): array
    {
        return [
            'id' => $a->id,
            'type' => $a->type,
            'status' => $a->currentStatus(),
            'title' => $a->title,
            'details' => $a->details ?? [],
            'warning' => $a->warning,
            'result' => $a->result,
            'error' => $a->error,
            'expires_at' => $a->expires_at?->toIso8601String(),
            'decided_at' => $a->decided_at?->toIso8601String(),
        ];
    }
}
