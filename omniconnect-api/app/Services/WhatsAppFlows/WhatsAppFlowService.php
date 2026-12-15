<?php

namespace App\Services\WhatsAppFlows;

use App\Exceptions\WhatsAppException;
use App\Models\Business;
use App\Models\User;
use App\Models\WhatsappFlow;
use App\Models\WhatsappFlowField;
use App\Models\WhatsappFlowScreen;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * WhatsApp Flows: builder CRUD (flow → screens → fields), publishing to Meta, two-way sync from Meta,
 * and the published-flow summaries used by the chatbot "WhatsApp Flow" node.
 *
 * Publishing always saves the flow as a draft first and flips it to published only after Meta accepts it,
 * so a Meta failure never leaves a "published" row WhatsApp has never seen.
 */
class WhatsAppFlowService
{
    public function __construct(private MetaFlowClient $meta) {}

    // ─── Read ──────────────────────────────────────────────────────────────────

    /** API shape: builder screens (snake_case) + the Flow JSON + Meta link state. */
    public function format(WhatsappFlow $flow): array
    {
        $flow->loadMissing('screens.fields');
        $screens = $this->screensOf($flow, withIds: true);

        return [
            'id' => $flow->id,
            'name' => $flow->name,
            'description' => $flow->description,
            'category' => $flow->category,
            'categories' => $this->categoriesOf($flow),
            // Written as JSON or built in Meta: saving `screens` replaces that document.
            'custom_json' => is_array($flow->flow_json),
            // Uppercase to match Meta's flow statuses (DRAFT | PUBLISHED | DEPRECATED).
            'status' => strtoupper((string) $flow->status),
            'meta_flow_id' => $flow->meta_flow_id,
            'meta_flow_status' => $flow->meta_flow_status,
            'meta_entry_screen_id' => $flow->meta_entry_screen_id,
            'meta_published_at' => $flow->meta_published_at?->toIso8601String(),
            'preview_url' => $flow->preview_url,
            'created_by' => $flow->created_by,
            'screens' => $screens,
            'json' => $this->flowJsonOf($flow, $screens),
            'created_at' => $flow->created_at?->toIso8601String(),
            'updated_at' => $flow->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Published flows for the chatbot node's "Select Flow" + Variables menus: one custom attribute per input
     * field (aligned with the Flow JSON component names, so submissions map straight back).
     */
    public function published(): array
    {
        return WhatsappFlow::query()->where('status', WhatsappFlow::PUBLISHED)->with('screens.fields')
            ->orderByDesc('updated_at')->get()
            ->map(function (WhatsappFlow $flow) {
                $inputs = [];
                foreach ($this->screensOf($flow) as $s) {
                    foreach ($s['fields'] as $f) {
                        if (! FlowJsonBuilder::isDisplayType($f['type'])) {
                            $inputs[] = $f;
                        }
                    }
                }
                $attributes = FlowJsonBuilder::deriveFieldAttributes($flow->name, array_column($inputs, 'label'));

                return [
                    'id' => $flow->id,
                    'name' => $flow->name,
                    'status' => strtoupper((string) $flow->status),
                    'categories' => $this->categoriesOf($flow),
                    'meta_flow_id' => $flow->meta_flow_id,
                    'meta_entry_screen_id' => $flow->meta_entry_screen_id,
                    'content_attribute' => FlowJsonBuilder::contentAttribute($flow->name),
                    'fields' => array_map(fn ($f, $i) => [
                        'label' => $f['label'],
                        'attribute' => $attributes[$i],
                        'type' => $f['type'],
                        'required' => $f['required'],
                    ] + (isset($f['options']) ? ['options' => $f['options']] : []), $inputs, array_keys($inputs)),
                    'created_at' => $flow->created_at?->toIso8601String(),
                ];
            })->values()->all();
    }

    public function nameExists(string $name, ?string $exceptId = null): bool
    {
        return WhatsappFlow::query()->where('name', trim($name))
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))->exists();
    }

    // ─── Write ─────────────────────────────────────────────────────────────────

    /**
     * @return array{flow: WhatsappFlow, error: ?WhatsAppException} error = the flow was saved as a draft but
     *                                                              Meta rejected the publish.
     */
    public function create(Business $b, ?User $user, array $data): array
    {
        $wantsPublish = ($data['status'] ?? null) === WhatsappFlow::PUBLISHED;

        $flow = DB::transaction(function () use ($data, $user) {
            $flow = WhatsappFlow::create([
                'created_by' => $user?->id,
                'name' => $this->normalizeName($data['name']),
                'description' => $data['description'] ?? null,
                ...$this->categoryAttributes($data),
                'status' => WhatsappFlow::DRAFT,
                'flow_json' => $data['json'] ?? null,
            ]);
            $screens = isset($data['json']) ? FlowJsonBuilder::parseScreens($data['json']) : ($data['screens'] ?? []);
            $this->replaceScreens($flow, $screens);

            return $flow;
        });

        return ['flow' => $flow, 'error' => $wantsPublish ? $this->tryPublish($b, $flow) : null];
    }

    /**
     * @return array{flow: WhatsappFlow, error: ?WhatsAppException, reason?: string}
     *                                                                               reason = 'locked' when the flow isn't an editable draft.
     */
    public function update(Business $b, WhatsappFlow $flow, array $data): array
    {
        // Published flows may be live in conversations; deprecated ones are retired on Meta. Both are read-only.
        if ($flow->status !== WhatsappFlow::DRAFT) {
            return ['flow' => $flow, 'error' => null, 'reason' => 'locked'];
        }
        $wantsPublish = ($data['status'] ?? null) === WhatsappFlow::PUBLISHED;

        DB::transaction(function () use ($flow, $data, $wantsPublish) {
            $scalar = [];
            if (array_key_exists('name', $data)) {
                $scalar['name'] = $this->normalizeName($data['name']);
            }
            if (array_key_exists('description', $data)) {
                $scalar['description'] = $data['description'];
            }
            if (array_key_exists('category', $data) || array_key_exists('categories', $data)) {
                $scalar += $this->categoryAttributes($data);
            }
            if (isset($data['status']) && ! $wantsPublish) {
                $scalar['status'] = $data['status'];
            }
            if (array_key_exists('json', $data)) {
                // Hand-edited Flow JSON is what gets published; screens are re-derived for the builder preview.
                $scalar['flow_json'] = $data['json'];
                $this->replaceScreens($flow, FlowJsonBuilder::parseScreens($data['json']));
            } elseif (array_key_exists('screens', $data)) {
                $scalar['flow_json'] = null;
                $this->replaceScreens($flow, $data['screens']);
            }
            if ($scalar) {
                $flow->update($scalar);
            }
        });
        $flow->refresh();

        return ['flow' => $flow, 'error' => $wantsPublish ? $this->tryPublish($b, $flow) : null];
    }

    /**
     * Meta first: a flow deleted locally but still live on WhatsApp would come back on the next sync.
     *
     * @return array{ok: bool, message?: string}
     */
    public function delete(Business $b, WhatsappFlow $flow): array
    {
        if ($flow->meta_flow_id && MetaFlowClient::connected($b)) {
            $removed = $this->meta->remove($b, $flow->meta_flow_id);
            if (! $removed['ok']) {
                return ['ok' => false, 'message' => "Couldn't remove the flow from WhatsApp: ".$removed['message']];
            }
        }
        DB::transaction(function () use ($flow) {
            $this->deleteScreens($flow);
            $flow->delete();
        });

        return ['ok' => true];
    }

    // ─── Publish ───────────────────────────────────────────────────────────────

    /** Publishes the flow; returns the Meta failure (the flow then stays an editable draft) or null on success. */
    private function tryPublish(Business $b, WhatsappFlow $flow): ?WhatsAppException
    {
        try {
            $this->publish($b, $flow);

            return null;
        } catch (WhatsAppException $e) {
            Log::warning('[WhatsAppFlow] Publish failed', ['flow' => $flow->id, 'error' => $e->getMessage()]);

            return $e;
        }
    }

    /** What stops this form from being published. JSON written by hand is left to Meta's own check. */
    public function problems(?WhatsappFlow $flow, array $data): array
    {
        if (isset($data['json']) || (! array_key_exists('screens', $data) && is_array($flow?->flow_json))) {
            return [];
        }

        return FlowJsonBuilder::problems($data['screens'] ?? ($flow ? $this->screensOf($flow) : []));
    }

    /** Builds the Flow JSON, creates + publishes it on Meta, and stores the Meta link. */
    public function publish(Business $b, WhatsappFlow $flow): void
    {
        if (! MetaFlowClient::connected($b)) {
            throw WhatsAppException::notConnected();
        }
        $flow->load('screens.fields');
        $flowJson = $this->flowJsonOf($flow, $this->screensOf($flow));
        $meta = $this->meta->provision($b, $flow->name, $this->categoriesOf($flow), $flowJson);

        $flow->update([
            'status' => WhatsappFlow::PUBLISHED,
            'meta_flow_id' => $meta['meta_flow_id'],
            'meta_flow_status' => $meta['status'],
            'meta_entry_screen_id' => FlowJsonBuilder::firstScreenIdFrom($flowJson) ?? FlowJsonBuilder::firstScreenId(),
            'meta_published_at' => now(),
            'preview_url' => $meta['preview_url'] ?? null,
        ]);
    }

    // ─── Sync from Meta ────────────────────────────────────────────────────────

    private static function localStatus(string $metaStatus): string
    {
        return match ($metaStatus) {
            'DRAFT' => WhatsappFlow::DRAFT,
            'DEPRECATED' => WhatsappFlow::DEPRECATED,
            default => WhatsappFlow::PUBLISHED, // PUBLISHED, BLOCKED, THROTTLED are still-live states
        };
    }

    /**
     * Two-way reconciliation (Meta is the source of truth), mirroring the message-template sync:
     *  - tracked Meta flows → refresh name/status drift (and backfill the entry screen);
     *  - Meta flows matching an unlinked local flow by name → adopt the Meta id;
     *  - Meta-only flows → import (with best-effort screens);
     *  - local flows whose Meta flow is gone, and "published" rows never provisioned → back to drafts.
     *
     * @return array{synced: int, imported: int, updated: int, linked: int, reverted: int}
     */
    public function sync(Business $b, ?User $user): array
    {
        if (! MetaFlowClient::connected($b)) {
            throw WhatsAppException::notConnected();
        }
        $metaFlows = $this->meta->list($b);
        $locals = WhatsappFlow::query()->get();

        $byMetaId = [];
        $unlinkedByName = [];
        foreach ($locals as $f) {
            if ($f->meta_flow_id) {
                $byMetaId[(string) $f->meta_flow_id] = $f;
            } else {
                $unlinkedByName[mb_strtolower(trim($f->name))] ??= $f;
            }
        }

        $imported = $updated = $linked = $reverted = 0;
        $seen = [];

        foreach ($metaFlows as $m) {
            $seen[$m['id']] = true;
            $status = self::localStatus($m['status']);

            // Deprecated flows are retired on Meta — never import/adopt them; a linked row mirrors the status.
            if ($m['status'] === 'DEPRECATED') {
                $retired = $byMetaId[$m['id']] ?? null;
                if ($retired && ($retired->status !== WhatsappFlow::DEPRECATED || $retired->meta_flow_status !== $m['status'])) {
                    $retired->update(['status' => WhatsappFlow::DEPRECATED, 'meta_flow_status' => $m['status']]);
                    $updated++;
                }

                continue;
            }

            if ($existing = $byMetaId[$m['id']] ?? null) {
                $changes = [];
                if ($existing->name !== $m['name']) {
                    $changes['name'] = $m['name'];
                }
                if ($existing->status !== $status) {
                    $changes['status'] = $status;
                }
                if ($existing->meta_flow_status !== $m['status']) {
                    $changes['meta_flow_status'] = $m['status'];
                }
                // Sending needs the entry screen (foreign flows don't use SCREEN_A) — backfill when missing.
                if (! $existing->meta_entry_screen_id && ($entry = FlowJsonBuilder::firstScreenIdFrom($this->meta->fetchFlowJson($b, $m['id'])))) {
                    $changes['meta_entry_screen_id'] = $entry;
                }
                if ($changes) {
                    $existing->update($changes);
                    $updated++;
                }

                continue;
            }

            $key = mb_strtolower(trim($m['name']));
            if ($adoptee = $unlinkedByName[$key] ?? null) {
                $adoptee->update([
                    'name' => $m['name'],
                    'status' => $status,
                    'meta_flow_id' => $m['id'],
                    'meta_flow_status' => $m['status'],
                    'meta_entry_screen_id' => FlowJsonBuilder::firstScreenIdFrom($this->meta->fetchFlowJson($b, $m['id'])),
                    'meta_published_at' => $status === WhatsappFlow::PUBLISHED ? ($adoptee->meta_published_at ?? now()) : $adoptee->meta_published_at,
                ]);
                unset($unlinkedByName[$key]);
                $byMetaId[$m['id']] = $adoptee;
                $linked++;

                continue;
            }

            $flowJson = $this->meta->fetchFlowJson($b, $m['id']);
            $categories = array_values(array_filter($m['categories'], fn ($c) => in_array($c, FlowJsonBuilder::META_CATEGORIES, true)));
            $created = WhatsappFlow::create([
                'created_by' => $user?->id,
                'name' => $m['name'],
                'category' => FlowJsonBuilder::categoryLabel($categories[0] ?? null),
                'categories' => $categories ?: ['OTHER'],
                'status' => $status,
                'flow_json' => $flowJson,
                'meta_flow_id' => $m['id'],
                'meta_flow_status' => $m['status'],
                'meta_entry_screen_id' => FlowJsonBuilder::firstScreenIdFrom($flowJson),
                'meta_published_at' => $status === WhatsappFlow::PUBLISHED ? now() : null,
            ]);
            $this->importScreens($created, $flowJson);
            $imported++;
        }

        foreach ($locals as $flow) {
            // Linked locally but gone from Meta (deleted in WhatsApp Manager) → editable draft again.
            if ($flow->meta_flow_id && ! isset($seen[(string) $flow->meta_flow_id])) {
                $flow->update([
                    'status' => WhatsappFlow::DRAFT, 'meta_flow_id' => null, 'meta_flow_status' => null,
                    'meta_entry_screen_id' => null, 'meta_published_at' => null, 'preview_url' => null,
                ]);
                $reverted++;

                continue;
            }
            // "Published" without a Meta id and nothing to adopt — never provisioned, so revert to draft.
            if (! $flow->meta_flow_id && $flow->status === WhatsappFlow::PUBLISHED) {
                $flow->update(['status' => WhatsappFlow::DRAFT]);
                $reverted++;
            }
        }

        return ['synced' => $imported + $updated + $linked + $reverted, 'imported' => $imported, 'updated' => $updated, 'linked' => $linked, 'reverted' => $reverted];
    }

    /** Best-effort screen import from a fetched Flow JSON — a failure only costs the in-app preview. */
    private function importScreens(WhatsappFlow $flow, ?array $flowJson): void
    {
        $screens = FlowJsonBuilder::parseScreens($flowJson);
        if (! $screens) {
            return;
        }
        try {
            DB::transaction(fn () => $this->replaceScreens($flow, $screens));
        } catch (\Throwable $e) {
            Log::warning('[WhatsAppFlow] Screen import failed', ['flow' => $flow->id, 'error' => $e->getMessage()]);
        }
    }

    // ─── Helpers ───────────────────────────────────────────────────────────────

    /** Wipes the flow's screens/fields (fields cascade) and recreates them in order. */
    private function replaceScreens(WhatsappFlow $flow, array $screens): void
    {
        $this->deleteScreens($flow);
        foreach (array_values($screens) as $si => $screen) {
            $row = WhatsappFlowScreen::create([
                'whatsapp_flow_id' => $flow->id,
                'title' => (string) ($screen['title'] ?? ''),
                'subtitle' => trim((string) ($screen['subtitle'] ?? '')) ?: null,
                'button_label' => (string) ($screen['button_label'] ?? ''),
                'position' => $si,
            ]);
            foreach (array_values($screen['fields'] ?? []) as $fi => $field) {
                WhatsappFlowField::create([
                    'whatsapp_flow_screen_id' => $row->id,
                    'type' => $field['type'],
                    'label' => (string) ($field['label'] ?? ''),
                    'required' => (bool) ($field['required'] ?? false),
                    'supporting_text' => isset($field['supporting_text']) && $field['supporting_text'] !== '' ? $field['supporting_text'] : null,
                    'options' => $field['options'] ?? null,
                    'position' => $fi,
                ]);
            }
        }
        $flow->unsetRelation('screens');
    }

    private function deleteScreens(WhatsappFlow $flow): void
    {
        $screenIds = WhatsappFlowScreen::query()->where('whatsapp_flow_id', $flow->id)->pluck('id');
        if ($screenIds->isNotEmpty()) {
            WhatsappFlowField::query()->whereIn('whatsapp_flow_screen_id', $screenIds)->delete();
            WhatsappFlowScreen::query()->whereIn('id', $screenIds)->delete();
        }
    }

    private function screensOf(WhatsappFlow $flow, bool $withIds = false): array
    {
        $flow->loadMissing('screens.fields');

        return $flow->screens->map(fn (WhatsappFlowScreen $s) => ($withIds ? ['id' => $s->id] : []) + [
            'title' => $s->title,
            'subtitle' => $s->subtitle,
            'button_label' => $s->button_label,
            'fields' => $s->fields->map(fn (WhatsappFlowField $f) => ($withIds ? ['id' => $f->id] : []) + [
                'type' => $f->type,
                'label' => $f->label,
                'required' => (bool) $f->required,
            ] + ($f->supporting_text ? ['supporting_text' => $f->supporting_text] : [])
              + ($f->options ? ['options' => $f->options] : []))->values()->all(),
        ])->values()->all();
    }

    /** The Flow JSON to show/publish: the hand-edited document if any, else generated from the screens. */
    private function flowJsonOf(WhatsappFlow $flow, array $screens): array
    {
        $json = $flow->flow_json;
        if (is_array($json) && is_array($json['screens'] ?? null)) {
            return $json + ['version' => FlowJsonBuilder::version()];
        }

        return FlowJsonBuilder::build($flow->name, $screens);
    }

    private function categoriesOf(WhatsappFlow $flow): array
    {
        $categories = array_values(array_filter((array) ($flow->categories ?? []), fn ($c) => in_array($c, FlowJsonBuilder::META_CATEGORIES, true)));

        return $categories ?: [FlowJsonBuilder::mapCategory($flow->category)];
    }

    /** `category` (free text) and/or `categories` (Meta enum list) → both columns, kept consistent. */
    private function categoryAttributes(array $data): array
    {
        $categories = array_values(array_unique(array_map('strtoupper', (array) ($data['categories'] ?? []))));
        $category = isset($data['category']) && trim((string) $data['category']) !== '' ? trim((string) $data['category']) : null;
        if (! $categories) {
            $categories = [FlowJsonBuilder::mapCategory($category)];
        }

        return ['category' => $category ?? FlowJsonBuilder::categoryLabel($categories[0]), 'categories' => $categories];
    }

    private function normalizeName(string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $name));
    }
}
