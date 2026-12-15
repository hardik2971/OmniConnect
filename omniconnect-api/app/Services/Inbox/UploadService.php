<?php

namespace App\Services\Inbox;

use App\Models\MediaUpload;
use App\Support\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Stores uploaded files on the public disk as MediaUpload rows, enforcing WhatsApp's per-type limits. */
class UploadService
{
    /** WhatsApp Cloud API media limits (bytes) and accepted MIME types. */
    public const LIMITS = [
        'image' => [5 * 1024 * 1024, ['image/jpeg', 'image/png']],
        'video' => [16 * 1024 * 1024, ['video/mp4', 'video/3gpp']],
        'audio' => [16 * 1024 * 1024, ['audio/aac', 'audio/amr', 'audio/mpeg', 'audio/mp4', 'audio/ogg', 'audio/opus', 'audio/x-m4a']],
        'document' => [100 * 1024 * 1024, null],
        'sticker' => [500 * 1024, ['image/webp']],
    ];

    public const BLOCKED_EXTENSIONS = ['php', 'phtml', 'phar', 'exe', 'bat', 'cmd', 'sh', 'js', 'html', 'htm', 'svg', 'msi', 'dll', 'com', 'scr', 'jar'];

    public function store(UploadedFile $file, ?string $forceType, ?string $userId, string $folder = 'uploads'): MediaUpload
    {
        $mime = (string) ($file->getMimeType() ?: $file->getClientMimeType() ?: 'application/octet-stream');
        // Sound recordings in an MP4 or Ogg container can be detected as video or plain data.
        if (str_starts_with((string) $file->getClientMimeType(), 'audio/') && in_array($mime, ['video/mp4', 'application/ogg', 'video/ogg'], true)) {
            $mime = $mime === 'video/mp4' ? 'audio/mp4' : 'audio/ogg';
        }
        $ext = strtolower($file->getClientOriginalExtension() ?: (string) $file->guessExtension());
        if (in_array($ext, self::BLOCKED_EXTENSIONS, true)) {
            throw ValidationException::withMessages(['file' => 'This file type is not allowed.']);
        }
        $type = $forceType ?? self::typeFor($mime);
        [$max, $mimes] = self::LIMITS[$type] ?? self::LIMITS['document'];
        if ($mimes !== null && ! in_array(strtok($mime, ';'), $mimes, true)) {
            throw ValidationException::withMessages(['file' => ucfirst($type).' must be one of: '.implode(', ', $mimes).'.']);
        }
        if ($file->getSize() > $max) {
            throw ValidationException::withMessages(['file' => ucfirst($type).' files can be at most '.round($max / 1048576, 1).' MB on WhatsApp.']);
        }

        $folder = trim(preg_replace('/[^a-z0-9_\-]/i', '', $folder), '-_') ?: 'uploads';
        $path = $file->storeAs($folder.'/'.Tenant::idOrFail().'/'.now()->format('Y/m'), Str::uuid().($ext ? '.'.$ext : ''), 'public');
        if ($path === false) {
            throw ValidationException::withMessages(['file' => 'The file could not be stored.']);
        }

        return MediaUpload::create([
            'disk' => 'public',
            'path' => $path,
            'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
            'mime_type' => $mime,
            'media_type' => $type,
            'size' => $file->getSize(),
            'uploaded_by' => $userId,
        ]);
    }

    public function format(MediaUpload $u): array
    {
        return [
            'id' => $u->id,
            'url' => $u->publicUrl(),
            'mime_type' => $u->mime_type,
            'file_name' => $u->original_name,
            'size' => (int) $u->size,
            'media_type' => $u->media_type,
            'created_at' => $u->created_at?->toIso8601String(),
        ];
    }

    public static function typeFor(string $mime): string
    {
        $mime = strtok($mime, ';');

        return match (true) {
            $mime === 'image/webp' => 'sticker',
            str_starts_with($mime, 'image/') => 'image',
            str_starts_with($mime, 'video/') => 'video',
            str_starts_with($mime, 'audio/') => 'audio',
            default => 'document',
        };
    }
}
