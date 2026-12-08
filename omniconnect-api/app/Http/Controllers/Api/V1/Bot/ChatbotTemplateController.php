<?php

namespace App\Http\Controllers\Api\V1\Bot;

use App\Http\Controllers\Controller;
use App\Services\Bot\ChatbotTemplateService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Read-only chatbot starter-template catalog (seeded by ChatbotTemplateSeeder). */
class ChatbotTemplateController extends Controller
{
    public function index(Request $request, ChatbotTemplateService $templates): JsonResponse
    {
        $filters = $request->validate([
            'industry' => 'nullable|string|max:100',
            'language' => 'nullable|string|max:20',
            'search' => 'nullable|string|max:255',
        ]);

        return ApiResponse::success($templates->list($filters), 'Chatbot templates fetched successfully.');
    }
}
