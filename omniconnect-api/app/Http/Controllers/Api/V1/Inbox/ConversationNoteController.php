<?php

namespace App\Http\Controllers\Api\V1\Inbox;

use App\Http\Controllers\Api\V1\CrudController;
use App\Models\Conversation;
use App\Models\ConversationNote;
use App\Support\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /conversation-notes — private agent notes on a conversation. Only the author (or an admin) edits/deletes. */
class ConversationNoteController extends CrudController
{
    protected string $model = ConversationNote::class;

    protected array $searchable = ['body'];

    protected array $filterable = ['conversation_id', 'user_id'];

    protected array $sortable = ['created_at', 'updated_at'];

    protected array $with = ['user:id,name'];

    protected function storeRules(Request $request): array
    {
        return [
            'conversation_id' => ['required', 'uuid'],
            'body' => ['required', 'string', 'max:5000'],
        ];
    }

    protected function updateRules(Request $request, Model $record): array
    {
        return ['body' => ['required', 'string', 'max:5000']];
    }

    protected function query(Request $request): Builder
    {
        // Notes from before a chat was deleted stay hidden, like its messages.
        return parent::query($request)->whereNotExists(fn ($q) => $q->from('conversations as hc')
            ->whereColumn('hc.id', 'conversation_notes.conversation_id')->whereColumn('hc.history_from', '>=', 'conversation_notes.created_at'));
    }

    protected function beforeSave(Request $request, Model $record, array $data): array
    {
        if (! $record->exists) {
            Conversation::findOrFail($data['conversation_id']);
            $data['user_id'] = $request->user()->id;
        } else {
            $this->authorizeAuthor($request, $record);
        }

        return $data;
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $note = ConversationNote::findOrFail($id);
        $this->authorizeAuthor($request, $note);
        $note->delete();

        return ApiResponse::success(null, 'Deleted');
    }

    protected function transform(Model $record): mixed
    {
        return [
            'id' => $record->id,
            'conversation_id' => $record->conversation_id,
            'body' => $record->body,
            'author' => $record->user ? ['id' => $record->user->id, 'name' => $record->user->name] : null,
            'user_id' => $record->user_id,
            'created_at' => $record->created_at?->toIso8601String(),
            'updated_at' => $record->updated_at?->toIso8601String(),
        ];
    }

    private function authorizeAuthor(Request $request, Model $note): void
    {
        if ($note->user_id !== $request->user()->id && ! $request->user()->hasAnyRole([])) {
            abort(403, 'Only the author can change this note.');
        }
    }
}
