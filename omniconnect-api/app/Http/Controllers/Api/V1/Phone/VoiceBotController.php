<?php

namespace App\Http\Controllers\Api\V1\Phone;

use App\Http\Controllers\Api\V1\CrudController;
use App\Models\VoiceBot;
use App\Models\VoiceCampaign;
use App\Services\Phone\Voices;
use App\Support\ApiResponse;
use App\Support\ContactText;
use App\Support\Phone;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** /phone/voice-bots */
class VoiceBotController extends CrudController
{
    protected string $model = VoiceBot::class;

    protected array $filterable = ['is_active'];

    protected array $with = ['aiChatbot:id,name', 'lines'];

    protected function query(Request $request): Builder
    {
        return parent::query($request)->withCount('calls');
    }

    public function voices(): JsonResponse
    {
        return ApiResponse::success(Voices::options());
    }

    protected function storeRules(Request $request): array
    {
        return [
            'name' => ['required', 'string', 'max:100', Rule::unique('voice_bots', 'name')->where('business_id', Tenant::idOrFail())->ignore($request->route('id'))],
            'voice' => ['required', Rule::in(array_keys(Voices::ALL))],
            'greeting' => ['required', 'string', 'max:500', self::spokenText()],
            'instructions' => ['required', 'string', 'max:4000'],
            'ai_chatbot_id' => ['nullable', 'uuid', Rule::exists('ai_chatbots', 'id')->where('business_id', Tenant::idOrFail())],
            'transfer_number' => ['nullable', 'string', 'regex:/^\+[0-9 ()\-]{8,24}$/'],
            'max_minutes' => ['integer', 'between:1,15'],
            'temperature' => ['numeric', 'between:0,1'],
            'is_active' => ['boolean'],
        ];
    }

    /** A text with contact fields must not contain a field that doesn't exist. */
    public static function spokenText(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) {
            if ($problem = ContactText::problem((string) $value)) {
                $fail($problem);
            }
        };
    }

    protected function beforeSave(Request $request, Model $record, array $data): array
    {
        if (isset($data['voice'])) {
            $data['language'] = Voices::language($data['voice']);
        }
        if (! empty($data['transfer_number'])) {
            $data['transfer_number'] = '+'.Phone::digits($data['transfer_number']);
        }

        return $record->exists ? $data : $data + ['created_by' => $request->user()->id];
    }

    protected function transform(Model $b): array
    {
        return ['id' => $b->id, 'name' => $b->name, 'voice' => $b->voice, 'voice_name' => Voices::ALL[$b->voice][0] ?? $b->voice, 'language' => $b->language,
            'language_name' => Voices::languageName($b->language), 'greeting' => $b->greeting, 'instructions' => $b->instructions,
            'ai_chatbot_id' => $b->ai_chatbot_id, 'ai_chatbot_name' => $b->aiChatbot?->name, 'transfer_number' => $b->transfer_number, 'max_minutes' => $b->max_minutes,
            'temperature' => (float) $b->temperature, 'is_active' => $b->is_active, 'numbers' => $b->lines->where('status', 'connected')->pluck('number')->values()->all(), 'calls_count' => (int) ($b->calls_count ?? 0),
            'created_at' => $b->created_at?->toIso8601String()];
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $bot = VoiceBot::findOrFail($id);
        if (VoiceCampaign::where('voice_bot_id', $bot->id)->whereIn('status', ['scheduled', 'running', 'paused'])->exists()) {
            return ApiResponse::error('A voice campaign still uses this bot. Cancel the campaign first.', 409);
        }
        $bot->delete();

        return ApiResponse::success(null, 'Deleted');
    }
}
