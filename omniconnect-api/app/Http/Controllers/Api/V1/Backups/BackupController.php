<?php

namespace App\Http\Controllers\Api\V1\Backups;

use App\Http\Controllers\Controller;
use App\Services\Backups\BackupService;
use App\Services\Backups\ChatImportService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** /backups — encrypted conversation backup export/import and WhatsApp chat (.txt) import. Administrators only. */
class BackupController extends Controller
{
    /** POST /backups/export {email?, modules?: conversations|contacts|tags|canned_responses|text_materials[]} → the encrypted ZIP as a download (X-Filename header); also e-mailed when email is given. */
    public function export(Request $request, BackupService $backups): BinaryFileResponse
    {
        $data = $request->validate([
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'modules' => ['sometimes', 'nullable', 'array', 'min:1'],
            'modules.*' => ['string', 'in:'.implode(',', BackupService::MODULES)],
        ]);
        $export = $backups->export($data['email'] ?? null, $data['modules'] ?? null);

        $response = response()->download($export['path'], $export['filename'], [
            'Content-Type' => 'application/zip',
            'X-Filename' => $export['filename'],
            'Access-Control-Expose-Headers' => 'X-Filename, Content-Disposition',
        ]);

        // Keep the file only while the e-mail (queued with the ZIP attached) still needs it.
        return empty($data['email']) ? $response->deleteFileAfterSend() : $response;
    }

    /** POST /backups/import (multipart: file=.zip, mode=merge|replace). */
    public function import(Request $request, BackupService $backups): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'max:102400'],
            'mode' => ['sometimes', 'nullable', 'in:'.BackupService::MODE_MERGE.','.BackupService::MODE_REPLACE],
        ]);
        $file = $request->file('file');
        if (strtolower($file->getClientOriginalExtension()) !== 'zip') {
            return ApiResponse::error('Only ZIP files are allowed', 400);
        }
        $mode = $data['mode'] ?? BackupService::MODE_MERGE;
        $result = $backups->import($file->getRealPath(), $mode);

        return ApiResponse::success($result, "Backup imported successfully ({$mode} mode)");
    }

    /** POST /backups/import-chat — parsed messages[] (reference payload) or a raw .txt/.zip export in `file`. */
    public function importChat(Request $request, ChatImportService $chats): JsonResponse
    {
        $data = $request->validate(ChatImportService::rules());
        $result = $chats->import($data, $request->file('file'));

        $message = "Imported {$result['imported']['messages']} message(s)";
        if ($result['skipped']['duplicates']) {
            $message .= ", skipped {$result['skipped']['duplicates']} duplicate(s)";
        }

        return ApiResponse::success($result, $message);
    }
}
