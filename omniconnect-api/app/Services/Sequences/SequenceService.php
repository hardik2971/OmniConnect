<?php

namespace App\Services\Sequences;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\MessageTemplate;
use App\Models\Sequence;
use App\Models\SequenceRecipient;
use App\Models\SequenceStep;
use App\Models\User;
use App\Services\Campaigns\CampaignException;
use App\Services\Campaigns\CampaignService;
use App\Services\Inbox\ConversationService;
use App\Support\Tenant;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Sequences CRUD (port of sequence.service). Steps reference core-owned materials
 * (text_materials.content, media_materials.url/type/title), read through MaterialLookup.
 */
class SequenceService
{
    public const SORTABLE = ['name', 'created_at', 'updated_at'];

    public static function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';
        $time = 'regex:/^\d{1,2}:\d{2}(:\d{2})?$/';

        return [
            'name' => [$req, 'string', 'max:255', 'regex:/\S/'],
            'stop_on_reply' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'steps' => [$req, 'array', 'min:1', 'max:50'],
            'steps.*.sort_order' => ['required', 'integer', 'min:1'],
            'steps.*.is_enabled' => ['sometimes', 'boolean'],
            'steps.*.step_type' => ['required', Rule::in(SequenceStep::TYPES)],
            'steps.*.text_material_id' => ['sometimes', 'nullable', 'uuid'],
            'steps.*.message_template_id' => ['sometimes', 'nullable', 'uuid'],
            'steps.*.media_material_id' => ['sometimes', 'nullable', 'uuid'],
            'steps.*.template_language' => ['sometimes', 'nullable', 'string', 'min:1', 'max:10'],
            'steps.*.template_variables' => ['sometimes', 'nullable', 'array'],
            'steps.*.delay_value' => ['sometimes', 'integer', 'min:0'],
            'steps.*.delay_unit' => ['sometimes', Rule::in(['minutes', 'hours', 'days'])],
            'steps.*.send_between_start' => ['sometimes', 'nullable', $time],
            'steps.*.send_between_end' => ['sometimes', 'nullable', $time],
            'steps.*.days_of_week' => ['sometimes', 'nullable', 'array'],
            'steps.*.days_of_week.*' => ['integer', 'min:1', 'max:7'],
        ];
    }

    public function paginate(array $filters, int $perPage = 20): LengthAwarePaginator
    {
        $q = Sequence::query()->with(['steps:id,sequence_id,sort_order,is_enabled,step_type,delay_value,delay_unit']);
        if (($search = trim((string) ($filters['search'] ?? ''))) !== '') {
            $q->where('name', 'like', '%'.addcslashes($search, '%_\\').'%');
        }
        if (array_key_exists('is_active', $filters) && $filters['is_active'] !== null && $filters['is_active'] !== '') {
            $q->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }
        [$field, $order] = array_pad(explode(':', (string) ($filters['sort'] ?? '')), 2, null);
        $order = strtolower((string) ($filters['order'] ?? $order ?? 'desc')) === 'asc' ? 'asc' : 'desc';
        $field = in_array($field, self::SORTABLE, true) ? $field : 'updated_at';

        $page = $q->orderBy($field, $order)->orderBy('id')
            ->paginate(min(max($perPage, 1), 100), ['*'], 'page', max(1, (int) ($filters['page'] ?? 1)));

        // Contacts currently inside each sequence, and everyone it ever enrolled.
        $ids = collect($page->items())->pluck('id')->all();
        if ($ids) {
            $counts = SequenceRecipient::query()->whereIn('sequence_id', $ids)
                ->selectRaw('sequence_id, COUNT(*) as enrolled')
                ->selectRaw("SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) as active")
                ->groupBy('sequence_id')->get()->keyBy('sequence_id');
            foreach ($page->items() as $sequence) {
                $row = $counts[$sequence->id] ?? null;
                $sequence->setAttribute('enrolled_count', (int) ($row->enrolled ?? 0));
                $sequence->setAttribute('active_count', (int) ($row->active ?? 0));
            }
        }

        return $page;
    }

    /**
     * Enrol contacts into the sequence on their latest conversation (one is opened when the
     * contact has none). Returns how many started and which contacts were skipped.
     *
     * @return array{enrolled: int, skipped: array<int, array{contact_id: string, reason: string}>}
     */
    public function enroll(Sequence $sequence, array $contactIds): array
    {
        if (! $sequence->is_active) {
            throw new CampaignException('This sequence is paused. Resume it before enrolling contacts.');
        }
        if ($this->enabledSteps($sequence->id)->isEmpty()) {
            throw new CampaignException('This sequence has no enabled steps.');
        }
        $engine = app(SequenceEngine::class);
        $enrolled = 0;
        $skipped = [];
        $contacts = Contact::query()->whereIn('id', array_values(array_unique($contactIds)))->get()->keyBy('id');
        foreach (array_values(array_unique($contactIds)) as $contactId) {
            $contact = $contacts->get($contactId);
            if (! $contact) {
                $skipped[] = ['contact_id' => $contactId, 'reason' => 'Contact not found.'];

                continue;
            }
            $conversation = Conversation::query()->where('contact_id', $contact->id)->orderByDesc('updated_at')->first()
                ?? app(ConversationService::class)->findOrCreateForContact($contact);
            $engine->startRecipient($sequence->business_id, $conversation->id, $contact->id, $sequence->id, 'manual');
            $enrolled++;
        }

        return ['enrolled' => $enrolled, 'skipped' => $skipped];
    }

    public function names(): Collection
    {
        return Sequence::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']);
    }

    public function find(string $id): Sequence
    {
        return Sequence::query()->with('steps.messageTemplate:id,name,language,status,meta_template_id')->findOrFail($id);
    }

    /** Sequence with steps, each step carrying its material summaries. */
    public function transform(Sequence $sequence): array
    {
        $row = $sequence->toArray();
        if ($sequence->relationLoaded('steps')) {
            $row['steps'] = $sequence->steps->map(function (SequenceStep $s) {
                $step = $s->toArray();
                $text = $s->text_material_id ? MaterialLookup::text($s->text_material_id) : null;
                $media = $s->media_material_id ? MaterialLookup::media($s->media_material_id) : null;
                $step['text_material'] = $text ? ['id' => $text['id'], 'title' => $text['title'] ?? null] : null;
                $step['media_material'] = $media ? array_intersect_key($media, array_flip(['id', 'title', 'type', 'url'])) : null;

                return $step;
            })->all();
        }

        return $row;
    }

    public function create(array $data, ?User $actor): Sequence
    {
        $name = $this->normalizeName($data['name']);
        $this->assertNameAvailable($name);
        $this->validateSteps($data['steps']);

        return DB::transaction(function () use ($data, $name, $actor) {
            $sequence = new Sequence([
                'name' => $name,
                'stop_on_reply' => $data['stop_on_reply'] ?? true,
                'is_active' => $data['is_active'] ?? true,
            ]);
            $sequence->created_by = $actor?->id;
            $sequence->save();
            $this->replaceSteps($sequence, $data['steps']);

            return $this->find($sequence->id);
        });
    }

    public function update(Sequence $sequence, array $data): Sequence
    {
        if (array_key_exists('name', $data)) {
            $data['name'] = $this->normalizeName($data['name']);
            $this->assertNameAvailable($data['name'], $sequence->id);
        }
        if (isset($data['steps'])) {
            $this->validateSteps($data['steps']);
        }

        return DB::transaction(function () use ($sequence, $data) {
            $sequence->fill(array_intersect_key($data, array_flip(['name', 'stop_on_reply', 'is_active'])))->save();
            if (isset($data['steps'])) {
                $this->replaceSteps($sequence, $data['steps']);
            }

            return $this->find($sequence->id);
        });
    }

    public function delete(Sequence $sequence): void
    {
        DB::transaction(function () use ($sequence) {
            SequenceStep::query()->where('sequence_id', $sequence->id)->delete();
            $sequence->delete();
        });
    }

    /** Enabled steps in send order. */
    public function enabledSteps(string $sequenceId): Collection
    {
        return SequenceStep::query()->where('sequence_id', $sequenceId)->where('is_enabled', true)
            ->orderBy('sort_order')->orderBy('created_at')->get();
    }

    /** The enabled step after $currentStepId (matched by id), or null when it was the last. */
    public function nextEnabledStep(string $sequenceId, string $currentStepId): ?SequenceStep
    {
        $steps = $this->enabledSteps($sequenceId)->values();
        $index = $steps->search(fn ($s) => $s->id === $currentStepId);

        return $index === false ? null : $steps->get($index + 1);
    }

    private function replaceSteps(Sequence $sequence, array $steps): void
    {
        SequenceStep::query()->where('sequence_id', $sequence->id)->delete();
        usort($steps, fn ($a, $b) => (int) $a['sort_order'] <=> (int) $b['sort_order']);
        foreach ($steps as $s) {
            $sequence->steps()->create([
                'sort_order' => (int) $s['sort_order'],
                'is_enabled' => $s['is_enabled'] ?? true,
                'step_type' => $s['step_type'],
                'text_material_id' => $s['text_material_id'] ?? null,
                'message_template_id' => $s['message_template_id'] ?? null,
                'media_material_id' => $s['media_material_id'] ?? null,
                'template_language' => $s['template_language'] ?? null,
                'template_variables' => $s['template_variables'] ?? null,
                'delay_value' => (int) ($s['delay_value'] ?? 0),
                'delay_unit' => $s['delay_unit'] ?? 'minutes',
                'send_between_start' => $s['send_between_start'] ?? null,
                'send_between_end' => $s['send_between_end'] ?? null,
                'days_of_week' => $s['days_of_week'] ?? null,
            ]);
        }
    }

    private function validateSteps(array $steps): void
    {
        foreach ($steps as $s) {
            $type = $s['step_type'];
            if ($type === 'text') {
                if (empty($s['text_material_id'])) {
                    throw new CampaignException('Text steps require a text material.');
                }
                if (! MaterialLookup::text($s['text_material_id'])) {
                    throw new CampaignException('One or more text materials are invalid.');
                }
            } elseif ($type === 'template') {
                if (empty($s['message_template_id'])) {
                    throw new CampaignException('Template steps require a message template.');
                }
                $t = MessageTemplate::query()->find($s['message_template_id']);
                if (! $t) {
                    throw new CampaignException('One or more message templates are invalid.');
                }
                if (! CampaignService::isTemplateEligible($t)) {
                    throw new CampaignException("Template \"{$t->name}\" is not approved for sending.");
                }
            } else {
                if (empty($s['media_material_id'])) {
                    throw new CampaignException("{$type} steps require a media material.");
                }
                $m = MaterialLookup::media($s['media_material_id']);
                if (! $m) {
                    throw new CampaignException('One or more media materials are invalid.');
                }
                if (! empty($m['type']) && strtolower((string) $m['type']) !== $type) {
                    throw new CampaignException("Media material type does not match step type \"{$type}\".");
                }
            }
        }
    }

    private function assertNameAvailable(string $name, ?string $exceptId = null): void
    {
        $q = Sequence::query()->where('name', $name);
        if ($exceptId) {
            $q->whereKeyNot($exceptId);
        }
        if ($q->exists()) {
            throw new CampaignException('A sequence with this name already exists.');
        }
    }

    private function normalizeName(string $name): string
    {
        return trim(preg_replace('/\s+/', ' ', $name));
    }
}
