<?php

namespace App\Http\Controllers\Api\V1\Inbox;

use App\Http\Controllers\Controller;
use App\Services\Inbox\UploadService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** /uploads — generic file uploads (chat attachments, template headers, …) stored on the public disk. */
class UploadController extends Controller
{
    public function __construct(private UploadService $uploads) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'file' => 'required|file|max:102400',
            'type' => 'nullable|in:image,video,audio,document,sticker',
            'folder' => 'nullable|string|max:40',
        ]);
        $upload = $this->uploads->store($request->file('file'), $data['type'] ?? null, $request->user()->id, $data['folder'] ?? 'uploads');

        return ApiResponse::created($this->uploads->format($upload), 'Uploaded');
    }

    public function batch(Request $request): JsonResponse
    {
        $request->validate([
            'files' => 'required|array|min:1|max:10',
            'files.*' => 'file|max:102400',
            'folder' => 'nullable|string|max:40',
        ]);
        $folder = $request->input('folder', 'uploads');
        $items = DB::transaction(fn () => array_map(
            fn ($file) => $this->uploads->format($this->uploads->store($file, null, $request->user()->id, $folder)),
            $request->file('files'),
        ));

        return ApiResponse::created($items, count($items).' files uploaded');
    }
}
