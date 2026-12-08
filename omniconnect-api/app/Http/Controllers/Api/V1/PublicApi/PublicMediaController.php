<?php

namespace App\Http\Controllers\Api\V1\PublicApi;

use App\Models\MediaUpload;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/** POST /public/media — scope media:write. Stores the file on the public disk; use the returned url as media_url. */
class PublicMediaController extends PublicApiController
{
    public function store(Request $request): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:102400']]);
        $file = $request->file('file');
        $mime = (string) ($file->getMimeType() ?: $file->getClientMimeType());
        $mediaType = match (true) {
            $mime === 'image/webp' && $request->input('type') === 'sticker' => 'sticker',
            str_starts_with($mime, 'image/') => 'image',
            str_starts_with($mime, 'video/') => 'video',
            str_starts_with($mime, 'audio/') => 'audio',
            default => 'document',
        };
        $path = $file->store('connector-media/'.Tenant::idOrFail().'/'.now()->format('Y/m'), 'public');
        if (! $path) {
            return ApiResponse::error('Failed to store the uploaded file.', 500);
        }

        $media = MediaUpload::create([
            'disk' => 'public',
            'path' => $path,
            'url' => Storage::disk('public')->url($path),
            'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
            'mime_type' => $mime,
            'media_type' => $mediaType,
            'size' => $file->getSize(),
            'uploaded_by' => $this->token($request)->created_by,
        ]);

        return ApiResponse::created([
            'id' => $media->id,
            'url' => $media->url,
            'mime_type' => $media->mime_type,
            'media_type' => $media->media_type,
            'file_name' => $media->original_name,
            'size_bytes' => (int) $media->size,
        ], 'File uploaded successfully.');
    }
}
