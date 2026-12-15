<?php

namespace App\Http\Controllers\Api\V1\Inbox;

use App\Http\Controllers\Api\V1\CrudController;
use App\Models\ChatWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** /chat-widgets: the chat buttons a business puts on its websites. */
class ChatWidgetController extends CrudController
{
    protected string $model = ChatWidget::class;

    protected function storeRules(Request $request): array
    {
        $ask = 'sometimes|in:off,optional,required';
        $color = ['sometimes', 'regex:/^#[0-9a-fA-F]{6}$/'];
        $link = ['sometimes', 'nullable', 'string', 'max:1024', 'url:http,https'];

        return [
            'name' => 'required|string|max:100',
            'is_active' => 'boolean',
            'allowed_domains' => 'nullable|array|max:20',
            'allowed_domains.*' => 'string|max:255',
            'settings' => 'nullable|array',
            'settings.avatar_url' => $link,
            'settings.icon_url' => $link,
            'settings.shape' => 'sometimes|in:circle,rounded,square,pill',
            'settings.position' => 'sometimes|in:right,left',
            'settings.button_text' => 'sometimes|nullable|string|max:40',
            'settings.accent_color' => $color,
            'settings.title' => 'sometimes|nullable|string|max:60',
            'settings.subtitle' => 'sometimes|nullable|string|max:160',
            'settings.ask_name' => $ask,
            'settings.ask_email' => $ask,
            'settings.ask_phone' => $ask,
            'settings.allow_files' => 'sometimes|boolean',
        ];
    }

    protected function query(Request $request): Builder
    {
        return parent::query($request)->withCount(['visitors as chats_count' => fn ($q) => $q->whereNotNull('contact_id')]);
    }

    protected function beforeSave(Request $request, Model $record, array $data): array
    {
        if (array_key_exists('allowed_domains', $data)) {
            $data['allowed_domains'] = collect($data['allowed_domains'] ?? [])->map(fn ($d) => $this->domain((string) $d))->unique()->values()->all() ?: null;
        }
        if (array_key_exists('settings', $data)) {
            $data['settings'] = array_merge($record->settings ?? [], array_intersect_key($data['settings'] ?? [], ChatWidget::DEFAULTS));
        }
        if (! $record->exists) {
            $data['created_by'] = $request->user()->id;
        }

        return $data;
    }

    protected function transform(Model $record): mixed
    {
        return [
            'id' => $record->id,
            'name' => $record->name,
            'public_key' => $record->public_key,
            'is_active' => (bool) $record->is_active,
            'allowed_domains' => $record->allowed_domains ?: [],
            'settings' => $record->options(),
            'embed_code' => $record->embedCode(),
            'chats_count' => (int) ($record->chats_count ?? 0),
            'created_at' => $record->created_at?->toIso8601String(),
            'updated_at' => $record->updated_at?->toIso8601String(),
        ];
    }

    /** "https://www.shop.com/page" and "shop.com" both become a bare host name. */
    private function domain(string $value): string
    {
        $value = strtolower(trim($value));
        $host = (string) parse_url(str_contains($value, '://') ? $value : 'https://'.$value, PHP_URL_HOST);
        $host = preg_replace('/^(\*\.|www\.)/', '', $host);
        if (! preg_match('/^([a-z0-9]([a-z0-9-]*[a-z0-9])?)(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/', $host)) {
            throw ValidationException::withMessages(['allowed_domains' => '"'.$value.'" is not a website address.']);
        }

        return $host;
    }
}
