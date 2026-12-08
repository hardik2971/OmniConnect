<?php

namespace App\Http\Controllers\Api\V1\PublicApi;

use App\Models\MessageTemplate;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /public/message-templates — scope templates:read. */
class PublicTemplateController extends PublicApiController
{
    public static function sanitize(MessageTemplate $t): array
    {
        return [
            'id' => $t->id,
            'name' => $t->name,
            'category' => $t->category,
            'language' => $t->language,
            'status' => $t->status,
            'components' => $t->components,
            'parameter_format' => $t->parameter_format,
            'created_at' => $t->created_at,
            'updated_at' => $t->updated_at,
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $q = MessageTemplate::query();
        if ($search = trim((string) $request->query('search', ''))) {
            $q->where(fn ($w) => $w->where('name', 'like', "%{$search}%")->orWhere('meta_template_id', 'like', "%{$search}%"));
        }
        if ($request->filled('status')) {
            $q->where('status', strtoupper((string) $request->query('status')));
        }
        if ($request->filled('category')) {
            $q->where('category', strtoupper((string) $request->query('category')));
        }
        if ($request->filled('language')) {
            $q->where('language', $request->query('language'));
        }

        return ApiResponse::paginated($q->orderByDesc('updated_at')->paginate($this->perPage($request)),
            'Message templates fetched successfully.', fn (MessageTemplate $t) => self::sanitize($t));
    }

    public function show(string $id): JsonResponse
    {
        $t = MessageTemplate::query()->find($id);

        return $t ? ApiResponse::success(self::sanitize($t), 'Message template fetched successfully.')
            : ApiResponse::error('Message template not found.', 404);
    }
}
