<?php

namespace App\Services\Campaigns;

use App\Models\Drip;
use App\Models\DripMessage;
use App\Models\DripRecipientMessage;
use App\Models\MessageTemplate;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Drip templates CRUD (port of drip.service). Current tenant. */
class DripService
{
    public const SORTABLE = ['name', 'created_at', 'updated_at'];

    public static function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$req, 'string', 'max:255', 'regex:/\S/'],
            'stop_on_reply' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'messages' => [$req, 'array', 'min:1', 'max:50'],
            'messages.*.id' => ['sometimes', 'nullable', 'string'],
            'messages.*.sort_order' => ['required', 'integer', 'min:1'],
            'messages.*.is_enabled' => ['sometimes', 'boolean'],
            'messages.*.message_template_id' => ['required', 'uuid'],
            'messages.*.template_language' => ['sometimes', 'nullable', 'string', 'min:1', 'max:10'],
            'messages.*.template_variables' => ['sometimes', 'nullable', 'array'],
            'messages.*.delay_value' => ['sometimes', 'integer', 'min:0'],
            'messages.*.delay_unit' => ['sometimes', Rule::in(['minutes', 'hours', 'days'])],
            'messages.*.send_between_start' => ['sometimes', 'nullable', 'regex:/^\d{1,2}:\d{2}(:\d{2})?$/'],
            'messages.*.send_between_end' => ['sometimes', 'nullable', 'regex:/^\d{1,2}:\d{2}(:\d{2})?$/'],
            'messages.*.days_of_week' => ['sometimes', 'nullable', 'array'],
            'messages.*.days_of_week.*' => ['integer', 'min:1', 'max:7'],
        ];
    }

    public function paginate(array $filters, int $perPage = 20): LengthAwarePaginator
    {
        $q = Drip::query()->with(['messages:id,drip_id,sort_order,is_enabled,delay_value,delay_unit,message_template_id']);
        if (($search = trim((string) ($filters['search'] ?? ''))) !== '') {
            $q->where('name', 'like', '%'.addcslashes($search, '%_\\').'%');
        }
        if (array_key_exists('is_active', $filters) && $filters['is_active'] !== null && $filters['is_active'] !== '') {
            $q->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }
        [$field, $order] = array_pad(explode(':', (string) ($filters['sort'] ?? '')), 2, null);
        $order = strtolower((string) ($filters['order'] ?? $order ?? 'desc')) === 'asc' ? 'asc' : 'desc';
        $field = in_array($field, self::SORTABLE, true) ? $field : 'updated_at';

        return $q->orderBy($field, $order)->orderBy('id')
            ->paginate(min(max($perPage, 1), 100), ['*'], 'page', max(1, (int) ($filters['page'] ?? 1)));
    }

    public function names(): Collection
    {
        return Drip::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']);
    }

    public function find(string $id): Drip
    {
        return Drip::query()->with(['messages.messageTemplate:id,name,language,status,meta_template_id,category'])->findOrFail($id);
    }

    public function create(array $data, ?User $actor): Drip
    {
        $name = $this->normalizeName($data['name']);
        $this->assertNameAvailable($name);
        $this->validateTemplates($data['messages']);

        return DB::transaction(function () use ($data, $name, $actor) {
            $drip = new Drip([
                'name' => $name,
                'stop_on_reply' => $data['stop_on_reply'] ?? true,
                'is_active' => $data['is_active'] ?? true,
            ]);
            $drip->created_by = $actor?->id;
            $drip->save();
            foreach ($this->sorted($data['messages']) as $message) {
                $drip->messages()->create($this->stepFields($message));
            }

            return $this->find($drip->id);
        });
    }

    public function update(Drip $drip, array $data): Drip
    {
        if (array_key_exists('name', $data)) {
            $data['name'] = $this->normalizeName($data['name']);
            $this->assertNameAvailable($data['name'], $drip->id);
        }
        if (isset($data['messages'])) {
            $this->validateTemplates($data['messages']);
        }

        return DB::transaction(function () use ($drip, $data) {
            $drip->fill(array_intersect_key($data, array_flip(['name', 'stop_on_reply', 'is_active'])))->save();
            if (isset($data['messages'])) {
                $this->reconcileMessages($drip, $data['messages']);
            }

            return $this->find($drip->id);
        });
    }

    /** Delete the drip; steps that a campaign run delivered stay (history), the rest go. */
    public function delete(Drip $drip): void
    {
        DB::transaction(function () use ($drip) {
            foreach (DripMessage::query()->where('drip_id', $drip->id)->get(['id']) as $step) {
                if (! DripRecipientMessage::query()->where('drip_message_id', $step->id)->exists()) {
                    $step->delete();
                }
            }
            $drip->delete();
        });
    }

    /** Enabled steps in send order. */
    public function enabledSteps(string $dripId): Collection
    {
        return DripMessage::query()->where('drip_id', $dripId)->where('is_enabled', true)
            ->orderBy('sort_order')->orderBy('created_at')->with('messageTemplate')->get();
    }

    /**
     * Update steps in place by id (keeps delivery-history FKs valid); create new ones; drop removed
     * ones — hard delete when unreferenced, otherwise just disable.
     */
    private function reconcileMessages(Drip $drip, array $messages): void
    {
        $existing = DripMessage::query()->where('drip_id', $drip->id)->get()->keyBy('id');
        $kept = [];
        foreach ($this->sorted($messages) as $message) {
            $row = ! empty($message['id']) ? $existing->get($message['id']) : null;
            if ($row) {
                $row->update($this->stepFields($message));
                $kept[$row->id] = true;
            } else {
                $drip->messages()->create($this->stepFields($message));
            }
        }
        foreach ($existing as $id => $row) {
            if (isset($kept[$id])) {
                continue;
            }
            DripRecipientMessage::query()->where('drip_message_id', $id)->exists()
                ? $row->update(['is_enabled' => false])
                : $row->delete();
        }
    }

    private function stepFields(array $m): array
    {
        return [
            'sort_order' => (int) $m['sort_order'],
            'is_enabled' => $m['is_enabled'] ?? true,
            'message_template_id' => $m['message_template_id'],
            'template_language' => $m['template_language'] ?? null,
            'template_variables' => $m['template_variables'] ?? null,
            'delay_value' => (int) ($m['delay_value'] ?? 0),
            'delay_unit' => $m['delay_unit'] ?? 'minutes',
            'send_between_start' => $m['send_between_start'] ?? null,
            'send_between_end' => $m['send_between_end'] ?? null,
            'days_of_week' => $m['days_of_week'] ?? null,
        ];
    }

    private function sorted(array $messages): array
    {
        usort($messages, fn ($a, $b) => (int) $a['sort_order'] <=> (int) $b['sort_order']);

        return $messages;
    }

    private function validateTemplates(array $messages): void
    {
        $ids = array_values(array_unique(array_column($messages, 'message_template_id')));
        $templates = MessageTemplate::query()->whereIn('id', $ids)->get();
        if ($templates->count() !== count($ids)) {
            throw new CampaignException('One or more message templates are invalid.');
        }
        foreach ($templates as $t) {
            if (! CampaignService::isTemplateEligible($t)) {
                throw new CampaignException("Template \"{$t->name}\" is not approved for campaigns.");
            }
        }
    }

    private function assertNameAvailable(string $name, ?string $exceptId = null): void
    {
        $q = Drip::query()->where('name', $name);
        if ($exceptId) {
            $q->whereKeyNot($exceptId);
        }
        if ($q->exists()) {
            throw new CampaignException('A drip campaign with this name already exists.');
        }
    }

    private function normalizeName(string $name): string
    {
        return trim(preg_replace('/\s+/', ' ', $name));
    }
}
