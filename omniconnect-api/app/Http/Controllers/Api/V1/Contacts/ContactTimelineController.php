<?php

namespace App\Http\Controllers\Api\V1\Contacts;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\ContactNote;
use App\Services\Contacts\ContactActivityService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** /contacts/{id}/activity and /contacts/{id}/notes */
class ContactTimelineController extends Controller
{
    public function activity(Request $request, ContactActivityService $activity, string $id): JsonResponse
    {
        $data = $request->validate(['before' => 'nullable|date']);

        return ApiResponse::success($activity->feed(Contact::findOrFail($id), isset($data['before']) ? Carbon::parse($data['before'])->utc() : null, $request->user()));
    }

    public function storeNote(Request $request, string $id): JsonResponse
    {
        $contact = Contact::findOrFail($id);
        $data = $request->validate(['body' => 'required|string|max:4096']);
        $note = ContactNote::create(['contact_id' => $contact->id, 'user_id' => $request->user()->id, 'body' => $data['body']]);

        return ApiResponse::created($note->only(['id', 'contact_id', 'body', 'created_at']) + ['user_name' => $request->user()->name]);
    }

    /** Authors delete their own notes; owners and administrators delete any. */
    public function destroyNote(Request $request, string $id, string $noteId): JsonResponse
    {
        $note = ContactNote::where('contact_id', $id)->findOrFail($noteId);
        if ($note->user_id !== $request->user()->id && ! array_intersect($request->user()->roles(), Role::superRoles())) {
            return ApiResponse::error('You can only delete your own notes.', 403);
        }
        $note->delete();

        return ApiResponse::success(null, 'Deleted');
    }
}
