<?php

namespace App\Http\Controllers\Api\V1\Materials;

use App\Http\Controllers\Controller;
use App\Models\MediaMaterial;
use App\Models\MediaUpload;
use App\Services\Inbox\UploadService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/** /media-materials — reusable media (image | video | audio | document | sticker) for automations and replies. */
class MediaMaterialController extends Controller
{
    public const TYPES = ['image', 'video', 'audio', 'document', 'sticker'];

    public function __construct(private UploadService $uploads) {}

    public function index(Request $request, string $type): JsonResponse
    {
        $request->validate(['search' => 'nullable|string|max:100', 'per_page' => 'nullable|integer|min:1|max:100']);
        $q = MediaMaterial::where('type', $type);
        if ($search = trim((string) $request->query('search'))) {
            $q->where('title', 'like', "%{$search}%");
        }

        return ApiResponse::paginated($q->orderByDesc('created_at')->paginate(min(max((int) $request->query('per_page', 20), 1), 100)), 'OK',
            fn (MediaMaterial $m) => $this->format($m));
    }

    public function titles(string $type): JsonResponse
    {
        return ApiResponse::success(MediaMaterial::where('type', $type)->orderBy('title')->get(['id', 'title', 'url']));
    }

    public function show(string $id): JsonResponse
    {
        return ApiResponse::success($this->format(MediaMaterial::findOrFail($id)));
    }

    public function upload(Request $request, string $type): JsonResponse
    {
        $data = $request->validate([
            'file' => 'required|file|max:102400',
            'title' => ['required', 'string', 'max:255', Rule::unique('media_materials')->where('business_id', Tenant::id())->where('type', $type)],
        ]);
        $upload = $this->uploads->store($request->file('file'), $type, $request->user()->id, 'materials');
        $material = MediaMaterial::create([
            'type' => $type,
            'title' => trim($data['title']),
            'url' => $upload->publicUrl(),
            'media_upload_id' => $upload->id,
            'created_by' => $request->user()->id,
        ]);

        return ApiResponse::created($this->format($material));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $m = MediaMaterial::findOrFail($id);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255', Rule::unique('media_materials')->where('business_id', Tenant::id())->where('type', $m->type)->ignore($m->id)],
        ]);
        $m->update(['title' => trim($data['title'])]);

        return ApiResponse::success($this->format($m), 'Updated');
    }

    public function destroy(string $id): JsonResponse
    {
        $m = MediaMaterial::findOrFail($id);
        $upload = $m->media_upload_id ? MediaUpload::find($m->media_upload_id) : null;
        $m->delete();
        if ($upload && ! MediaMaterial::where('media_upload_id', $upload->id)->exists() && ! \App\Models\Message::where('media_id', $upload->id)->exists()) {
            if ($upload->disk !== 'meta') {
                Storage::disk($upload->disk)->delete($upload->path);
            }
            $upload->delete();
        }

        return ApiResponse::success(null, 'Deleted');
    }

    private function format(MediaMaterial $m): array
    {
        $upload = $m->media_upload_id ? MediaUpload::find($m->media_upload_id) : null;

        return [
            'id' => $m->id,
            'type' => $m->type,
            'title' => $m->title,
            'url' => $m->url,
            'media_upload_id' => $m->media_upload_id,
            'mime_type' => $upload?->mime_type,
            'file_name' => $upload?->original_name,
            'size' => $upload?->size,
            'created_by' => $m->created_by,
            'created_at' => $m->created_at?->toIso8601String(),
            'updated_at' => $m->updated_at?->toIso8601String(),
        ];
    }
}
