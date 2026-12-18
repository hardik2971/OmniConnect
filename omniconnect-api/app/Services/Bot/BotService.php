<?php

namespace App\Services\Bot;

use App\Models\BotEdge;
use App\Models\BotFlow;
use App\Models\BotFlowRun;
use App\Models\BotMedia;
use App\Models\BotNode;
use App\Models\Conversation;
use App\Models\ConversationBotSession;
use App\Models\PhoneLine;
use App\Services\Phone\VoiceFlow;
use App\Support\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Bot flow CRUD, whole-graph save/import/duplicate and media (current tenant). */
class BotService
{
    private const EXT_TO_MEDIA_TYPE = [
        'jpg' => 'image', 'jpeg' => 'image', 'png' => 'image', 'gif' => 'image', 'webp' => 'image',
        'mp4' => 'video', '3gp' => 'video', 'mov' => 'video',
        'mp3' => 'audio', 'wav' => 'audio', 'ogg' => 'audio', 'aac' => 'audio', 'amr' => 'audio',
        'pdf' => 'document', 'doc' => 'document', 'docx' => 'document', 'xls' => 'document', 'xlsx' => 'document',
        'ppt' => 'document', 'pptx' => 'document', 'txt' => 'document', 'csv' => 'document',
    ];

    public function __construct(private BotEngine $engine) {}

    /** Case-insensitive name clash within the business (excluding $excludeId on rename). */
    public function nameExists(string $name, ?string $excludeId = null): bool
    {
        return BotFlow::query()
            ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($name))])
            ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId))
            ->exists();
    }

    /** "Copy of X", then "Copy of X 1", "Copy of X 2"… (copies of copies stay in one series). */
    public function copyName(string $source): string
    {
        $root = trim($source);
        if (str_starts_with($root, 'Copy of ')) {
            $root = trim(preg_replace('/ \d+$/', '', substr($root, 8))) ?: $root;
        }
        for ($i = 0; $i < 100000; $i++) {
            $suffix = $i === 0 ? '' : ' '.$i;
            $candidate = 'Copy of '.mb_substr($root, 0, max(0, 255 - 8 - strlen($suffix))).$suffix;
            if (! $this->nameExists($candidate)) {
                return $candidate;
            }
        }

        return mb_substr('Copy of '.$root.' '.time(), 0, 255);
    }

    /** A free "<name> (2)"-style variant to suggest when an imported name is taken. */
    public function suggestName(string $name): string
    {
        $base = preg_replace('/\s*\(\d+\)$/', '', trim($name));
        for ($n = 2; $n < 1000; $n++) {
            if (! $this->nameExists("{$base} ({$n})")) {
                return "{$base} ({$n})";
            }
        }

        return "{$base} (".time().')';
    }

    public function paginate(array $filters, int $perPage = 25): LengthAwarePaginator
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $sort = in_array($filters['sort'] ?? null, ['created_at', 'updated_at', 'name'], true) ? $filters['sort'] : 'created_at';
        $order = strtolower((string) ($filters['order'] ?? '')) === 'asc' ? 'asc' : 'desc';

        $paginator = BotFlow::query()
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$search}%")->orWhere('description', 'like', "%{$search}%")))
            ->when(isset($filters['is_active']), fn ($q) => $q->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN)))
            ->when($filters['trigger_type'] ?? null, fn ($q, $type) => $q->where('trigger_type', $type))
            ->orderBy($sort, $order)
            ->paginate($perPage);

        $ids = collect($paginator->items())->pluck('id');
        if ($ids->isNotEmpty()) {
            // Run funnel per flow: Triggered, Steps finished (advanced past the start node), Finished.
            $stats = BotFlowRun::query()->whereIn('flow_id', $ids)
                ->selectRaw('flow_id, COUNT(*) as triggered')
                ->selectRaw('SUM(CASE WHEN step_count > 0 THEN 1 ELSE 0 END) as steps_finished')
                ->selectRaw("SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as finished")
                ->groupBy('flow_id')->get()->keyBy('flow_id');
            $graphs = BotFlow::query()->whereIn('id', $ids)->with($this->graphRelations())->get()->keyBy('id');

            $paginator->setCollection(collect($paginator->items())->map(function (BotFlow $flow) use ($stats, $graphs) {
                $data = $this->transform($graphs[$flow->id] ?? $flow);
                $s = $stats[$flow->id] ?? null;
                $data['triggered'] = (int) ($s->triggered ?? 0);
                $data['steps_finished'] = (int) ($s->steps_finished ?? 0);
                $data['finished'] = (int) ($s->finished ?? 0);

                return $data;
            }));
        }

        return $paginator;
    }

    /** Run history of one chatbot, newest first. */
    public function runs(string $flowId, array $filters, int $perPage = 20): LengthAwarePaginator
    {
        return BotFlowRun::query()->where('flow_id', $flowId)->with('conversation.contact:id,name,wa_id')
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->orderByDesc('started_at')->orderByDesc('id')->paginate($perPage)
            ->through(fn (BotFlowRun $r) => [
                'id' => $r->id, 'status' => $r->status, 'step_count' => $r->step_count,
                'started_at' => $r->started_at?->toISOString(), 'ended_at' => $r->ended_at?->toISOString(),
                'duration_seconds' => $r->ended_at && $r->started_at ? (int) abs($r->started_at->diffInSeconds($r->ended_at)) : null,
                'conversation_id' => $r->conversation_id, 'contact_name' => $r->conversation?->contact?->name,
            ]);
    }

    public function find(string $flowId): ?array
    {
        $flow = BotFlow::query()->with($this->graphRelations())->find($flowId);

        return $flow ? $this->transform($flow) + ['draft' => $this->draftOf($flow)] : null;
    }

    /** The unpublished graph in the same shape as `nodes` and `edges`, or null. */
    private function draftOf(BotFlow $flow): ?array
    {
        if (! is_array($flow->draft_graph)) {
            return null;
        }

        return [
            'nodes' => array_map(function (array $n) {
                $row = ['id' => (string) $n['client_id']] + array_diff_key($n, ['client_id' => 0]);
                if (is_array($row['media_items'] ?? null)) {
                    $row['media_items'] = array_map(fn ($m) => $m + ['url' => BotMedia::publicUrl((string) ($m['sys_filename'] ?? ''))], $row['media_items']);
                }

                return $row;
            }, $flow->draft_graph['nodes'] ?? []),
            'edges' => $flow->draft_graph['edges'] ?? [],
            'updated_at' => $flow->draft_updated_at?->toISOString(),
        ];
    }

    /**
     * A new chatbot always starts as a Draft (is_active=false): it has no steps yet, so it can't run.
     * Callers turn it live with PATCH /bot/flows/{id} once the graph passes liveProblems().
     */
    public function create(array $data, ?string $userId): BotFlow
    {
        return BotFlow::create([
            'name' => trim($data['name']),
            'description' => $data['description'] ?? null,
            'trigger_type' => $data['trigger_type'] ?? 'keyword',
            'trigger_keywords' => $this->cleanKeywords($data['trigger_keywords'] ?? null),
            'trigger_match' => $data['trigger_match'] ?? 'exact',
            'voice' => $data['voice'] ?? null,
            'is_active' => false,
            'created_by' => $userId,
        ]);
    }

    public function update(BotFlow $flow, array $data): BotFlow
    {
        if (array_key_exists('trigger_keywords', $data)) {
            $data['trigger_keywords'] = $this->cleanKeywords($data['trigger_keywords']);
        }
        if (isset($data['name'])) {
            $data['name'] = trim($data['name']);
        }
        $flow->fill(array_intersect_key($data, array_flip(['name', 'description', 'trigger_type', 'trigger_keywords', 'trigger_match', 'voice', 'is_active'])))->save();

        return $flow;
    }

    /**
     * What stops the flow from going live: no steps, no start step, or a step missing the
     * configuration the engine needs. Empty when the flow can run.
     *
     * @return list<string>
     */
    public function liveProblems(BotFlow $flow): array
    {
        return $this->graphProblems($flow, BotNode::where('flow_id', $flow->id)->orderBy('created_at')->get(),
            BotEdge::where('flow_id', $flow->id)->get(['source_node_id', 'condition_value'])->map(fn (BotEdge $e) => $e->only(['source_node_id', 'condition_value'])));
    }

    /**
     * Steps of a posted graph as models that were never saved (id = client_id), for checks and the dry run.
     *
     * @return Collection<int, BotNode>
     */
    public static function unsavedNodes(array $nodes): Collection
    {
        return collect($nodes)->map(function (array $data) {
            $node = new BotNode(array_intersect_key($data, array_flip(BotNode::ATTRIBUTES)));
            $node->id = (string) $data['client_id'];

            return $node;
        })->values();
    }

    /**
     * @param  Collection<int, BotNode>  $nodes
     * @param  Collection<int, array{source_node_id: string, condition_value: ?string}>|null  $edges  needed for the branch checks of voice steps
     * @return list<string>
     */
    public function graphProblems(BotFlow $flow, Collection $nodes, ?Collection $edges = null): array
    {
        if ($nodes->isEmpty()) {
            return ['Add at least one step and connect it to Start.'];
        }
        $problems = [];
        foreach ($nodes->reject(fn (BotNode $n) => VoiceFlow::fits((string) $n->node_type, $flow->isVoice()))->unique('node_type') as $n) {
            $problems[] = $flow->isVoice()
                ? 'The "'.(trim((string) $n->label) ?: VoiceFlow::label((string) $n->node_type)).'" step can\'t be used on a phone call.'
                : 'The "'.(trim((string) $n->label) ?: VoiceFlow::label((string) $n->node_type)).'" step works only in voice flows.';
        }
        if ($flow->isVoice()) {
            array_push($problems, ...VoiceFlow::problems($nodes, collect($edges ?? [])));
        }
        if (! $nodes->contains(fn (BotNode $n) => $n->is_start_node)) {
            $problems[] = 'Connect a step to Start.';
        } elseif ($flow->trigger_type === 'checkout_abandoned' && $nodes->first(fn (BotNode $n) => $n->is_start_node)->node_type !== 'template') {
            $problems[] = 'An abandoned cart chatbot has to start with a template step: the customer has not written to you in the last 24 hours, so WhatsApp allows nothing else.';
        }
        $filled = fn ($v) => is_array($v)
            ? count(array_filter($v, fn ($x) => $x !== null && $x !== '' && $x !== [])) > 0
            : trim((string) $v) !== '';
        foreach ($nodes as $n) {
            $missing = match ($n->node_type) {
                'message' => ! $filled($n->content_text) && ! $n->bot_media_id && ! $filled($n->media_items) ? 'a message or media' : null,
                'question' => ! $filled($n->content_text) ? 'the question text'
                    : (($n->input_type === 'choice' && in_array($n->choice_source, [null, '', 'manual'], true) && ! $filled($n->choices)) ? 'answer choices' : null),
                'condition' => ! $filled($n->conditions) ? 'at least one rule' : null,
                'webhook' => ! $filled($n->webhook_url) ? 'a URL' : null,
                'google_sheet' => (! $filled($n->spreadsheet_id) || ! $filled($n->sheet_name) || ! $filled($n->row_values)) ? 'a spreadsheet, sheet and columns' : null,
                'whatsapp_flow' => ! $filled($n->whatsapp_flow_id) ? 'a WhatsApp Flow' : null,
                'template' => ! $filled($n->template_id) ? 'a template' : null,
                'trigger_chatbot' => ! $filled($n->trigger_flow_id) ? 'a chatbot to start' : null,
                'assign_team' => ! $filled($n->team_ids) ? 'a team' : null,
                'assign_user' => ! $filled($n->assigned_user_id) ? 'an agent' : null,
                'update_chat_status' => ! $filled($n->chat_status) ? 'a status' : null,
                'set_tags' => ! $filled($n->tags) ? 'at least one tag' : null,
                'update_attribute' => ! $filled($n->attribute_updates) ? 'an attribute to update' : null,
                'time_delay' => (int) $n->delay_seconds <= 0 ? 'a delay' : null,
                'catalog' => ! $filled($n->catalog_set_ids) ? 'a product set' : null,
                'product' => ! $filled($n->product_ids) ? 'at least one product' : null,
                'notify_number' => ! $filled($n->notify_phone) ? 'a phone number' : null,
                'wait_reply' => (int) $n->wait_minutes <= 0 ? 'a waiting time' : null,
                'search_product' => $n->search_source === 'variable' && ! $filled($n->search_variable) ? 'the answer to search with' : null,
                'collect_payment', 'collect_payment_creem' => $n->payment_source === 'saved'
                    ? (! $filled($n->payment_request_id) ? 'a saved payment request' : null)
                    : (($n->payment_amount_mode === 'variable' ? ! $filled($n->payment_amount_variable) : (float) $n->payment_amount <= 0) ? 'an amount' : null),
                default => null,
            };
            if ($missing) {
                $label = trim((string) $n->label) ?: ucfirst(str_replace(['_', '-'], ' ', (string) $n->node_type));
                $problems[] = "The \"{$label}\" step needs {$missing}.";
            }
        }

        return $problems;
    }

    /**
     * The phone lines a voice flow answers. Lines added here stop using their voice bot; lines taken off
     * are answered by nobody until someone picks a voice bot or a flow for them again.
     *
     * @param  list<string>  $lineIds
     */
    public function linkPhoneLines(BotFlow $flow, array $lineIds): array
    {
        if (! $flow->isVoice()) {
            throw new \DomainException('Only a voice flow can answer phone lines.');
        }
        DB::transaction(function () use ($flow, $lineIds) {
            PhoneLine::where('bot_flow_id', $flow->id)->whereNotIn('id', $lineIds)->update(['bot_flow_id' => null]);
            PhoneLine::whereIn('id', $lineIds)->where('status', PhoneLine::CONNECTED)->update(['bot_flow_id' => $flow->id, 'voice_bot_id' => null]);
        });

        return $this->find($flow->id);
    }

    /** Deletes the flow; sessions, nodes, edges and media rows cascade. Media files are removed too. */
    public function delete(BotFlow $flow): void
    {
        $files = BotMedia::where('flow_id', $flow->id)->pluck('sys_filename');
        // Live sessions on this flow hand the conversation back to the inbox.
        $conversationIds = ConversationBotSession::where('flow_id', $flow->id)
            ->whereIn('status', [ConversationBotSession::ACTIVE, ConversationBotSession::WAITING])->pluck('conversation_id');

        DB::transaction(function () use ($flow, $conversationIds) {
            if ($conversationIds->isNotEmpty()) {
                Conversation::whereIn('id', $conversationIds)->update(['is_bot_active' => false]);
            }
            ConversationBotSession::where('flow_id', $flow->id)->delete();
            BotEdge::where('flow_id', $flow->id)->delete();
            BotNode::where('flow_id', $flow->id)->delete();
            BotMedia::where('flow_id', $flow->id)->delete();
            $flow->delete();
        });

        foreach ($files as $file) {
            Storage::disk('public')->delete(BotMedia::pathFor($file));
        }
    }

    /**
     * Replace the whole graph in one transaction, and drop any draft. Nodes carry a `client_id`; edges reference
     * nodes by client_id (or an existing node id). Base64 pending media are stored as BotMedia. A step that
     * existed before keeps its id, so customers in the middle of the flow carry on where they were.
     */
    public function saveGraph(BotFlow $flow, array $nodes, array $edges): array
    {
        $written = [];
        try {
            DB::transaction(function () use ($flow, $nodes, $edges, &$written) {
                $existing = BotNode::where('flow_id', $flow->id)->pluck('node_type', 'id');
                BotEdge::where('flow_id', $flow->id)->delete();
                BotNode::where('flow_id', $flow->id)->delete();

                $idMap = [];
                foreach ($nodes as $nodeData) {
                    $clientId = (string) $nodeData['client_id'];
                    $botMediaId = $nodeData['bot_media_id'] ?? null;

                    if (! empty($nodeData['pending_media_data']) && ! empty($nodeData['pending_media_filename'])) {
                        $stored = $this->persistBase64Media($flow, $nodeData['pending_media_data'], $nodeData['pending_media_filename'], $written);
                        $botMediaId = $stored['bot_media_id'];
                    }

                    $mediaItems = null;
                    if (isset($nodeData['media_items']) && is_array($nodeData['media_items'])) {
                        $mediaItems = [];
                        foreach ($nodeData['media_items'] as $item) {
                            if (! empty($item['pending_media_data']) && ! empty($item['pending_media_filename'])) {
                                $mediaItems[] = $this->persistBase64Media($flow, $item['pending_media_data'], $item['pending_media_filename'], $written);
                            } elseif (! empty($item['bot_media_id']) && ! empty($item['sys_filename'])) {
                                $ext = strtolower(pathinfo($item['sys_filename'], PATHINFO_EXTENSION));
                                $mediaItems[] = [
                                    'bot_media_id' => $item['bot_media_id'],
                                    'sys_filename' => $item['sys_filename'],
                                    'filename' => $item['filename'] ?? $item['sys_filename'],
                                    'media_type' => $item['media_type'] ?? (self::EXT_TO_MEDIA_TYPE[$ext] ?? 'document'),
                                ];
                            }
                        }
                    }

                    $attributes = array_intersect_key($nodeData, array_flip(BotNode::ATTRIBUTES));
                    $node = new BotNode(array_merge($attributes, ['bot_media_id' => $botMediaId, 'media_items' => $mediaItems]));
                    $node->flow_id = $flow->id;
                    if (($existing[$clientId] ?? null) === $node->node_type && ! isset($idMap[$clientId])) {
                        $node->id = $clientId;
                    }
                    $node->save();
                    $idMap[$clientId] = $node->id;
                }

                $validIds = array_flip(array_values($idMap));
                foreach (array_values($edges) as $i => $edgeData) {
                    $source = $idMap[$edgeData['source_node_id']] ?? $edgeData['source_node_id'];
                    $target = $idMap[$edgeData['target_node_id']] ?? $edgeData['target_node_id'];
                    if (! isset($validIds[$source], $validIds[$target])) {
                        continue;
                    }
                    $edge = new BotEdge([
                        'source_node_id' => $source, 'target_node_id' => $target,
                        'condition_value' => $edgeData['condition_value'] ?? null,
                        'label' => $edgeData['label'] ?? null,
                        'sort_order' => $edgeData['sort_order'] ?? $i,
                    ]);
                    $edge->flow_id = $flow->id;
                    $edge->save();
                }
                $flow->forceFill(['draft_graph' => null, 'draft_updated_at' => null, 'updated_at' => now()])->save();
            });
        } catch (\Throwable $e) {
            foreach ($written as $path) {
                Storage::disk('public')->delete($path);
            }
            throw $e;
        }

        return $this->find($flow->id);
    }

    /** Keep unpublished changes of a live flow beside the graph customers are using. */
    public function saveDraft(BotFlow $flow, array $nodes, array $edges): array
    {
        $flow->forceFill(['draft_graph' => ['nodes' => array_values($nodes), 'edges' => array_values($edges)], 'draft_updated_at' => now()])->save();

        return $this->find($flow->id);
    }

    public function discardDraft(BotFlow $flow): array
    {
        $flow->forceFill(['draft_graph' => null, 'draft_updated_at' => null])->save();

        return $this->find($flow->id);
    }

    /** Create the flow and its graph together; a failed graph write leaves no orphan flow. */
    public function import(array $data, ?string $userId): array
    {
        return DB::transaction(function () use ($data, $userId) {
            $flow = $this->create($data, $userId);

            return $this->saveGraph($flow, $data['nodes'] ?? [], $data['edges'] ?? []);
        });
    }

    /** Deep copy: flow row, media (files copied), nodes (fresh ids) and edges relinked. */
    public function duplicate(BotFlow $source, ?string $userId): array
    {
        $copied = [];
        try {
            $newId = DB::transaction(function () use ($source, $userId, &$copied) {
                $flow = BotFlow::create([
                    'name' => $this->copyName($source->name),
                    'description' => $source->description,
                    'trigger_type' => $source->trigger_type,
                    'trigger_keywords' => null, // keywords stay with the original so both don't fire
                    'trigger_match' => $source->trigger_match,
                    'voice' => $source->voice,
                    'is_active' => false, // a copy is a draft until someone turns it on
                    'created_by' => $userId ?? $source->created_by,
                ]);

                $disk = Storage::disk('public');
                $mediaMap = [];
                $fileMap = [];
                foreach (BotMedia::where('flow_id', $source->id)->get() as $m) {
                    $ext = pathinfo($m->sys_filename, PATHINFO_EXTENSION);
                    $newSys = pathinfo($m->sys_filename, PATHINFO_FILENAME).'-copy-'.Str::lower(Str::random(10)).($ext ? '.'.$ext : '');
                    if ($disk->exists(BotMedia::pathFor($m->sys_filename))) {
                        $disk->copy(BotMedia::pathFor($m->sys_filename), BotMedia::pathFor($newSys));
                        $copied[] = BotMedia::pathFor($newSys);
                    }
                    $copy = $m->replicate(['url']);
                    $copy->flow_id = $flow->id;
                    $copy->sys_filename = $newSys;
                    $copy->save();
                    $mediaMap[$m->id] = $copy->id;
                    $fileMap[$m->sys_filename] = $newSys;
                }

                $nodeMap = [];
                foreach (BotNode::where('flow_id', $source->id)->get() as $node) {
                    $copy = $node->replicate();
                    $copy->flow_id = $flow->id;
                    $copy->bot_media_id = $node->bot_media_id ? ($mediaMap[$node->bot_media_id] ?? null) : null;
                    if (is_array($node->media_items)) {
                        $copy->media_items = array_map(fn ($mi) => array_merge($mi, [
                            'bot_media_id' => isset($mi['bot_media_id']) ? ($mediaMap[$mi['bot_media_id']] ?? $mi['bot_media_id']) : null,
                            'sys_filename' => isset($mi['sys_filename']) ? ($fileMap[$mi['sys_filename']] ?? $mi['sys_filename']) : null,
                        ]), $node->media_items);
                    }
                    $copy->save();
                    $nodeMap[$node->id] = $copy->id;
                }

                foreach (BotEdge::where('flow_id', $source->id)->get() as $edge) {
                    if (! isset($nodeMap[$edge->source_node_id], $nodeMap[$edge->target_node_id])) {
                        continue;
                    }
                    $copy = $edge->replicate();
                    $copy->flow_id = $flow->id;
                    $copy->source_node_id = $nodeMap[$edge->source_node_id];
                    $copy->target_node_id = $nodeMap[$edge->target_node_id];
                    $copy->save();
                }

                return $flow->id;
            });
        } catch (\Throwable $e) {
            foreach ($copied as $path) {
                Storage::disk('public')->delete($path);
            }
            throw $e;
        }

        return $this->find($newId);
    }

    /** Store an uploaded file on the `public` disk under bot-media/ and create its row. */
    public function uploadMedia(BotFlow $flow, UploadedFile $file, string $mediaType): array
    {
        $ext = strtolower($file->getClientOriginalExtension() ?: ($file->guessExtension() ?? ''));
        $base = Str::limit(preg_replace('/[^a-zA-Z0-9._-]/', '_', pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)), 60, '');
        $sys = ($base !== '' ? $base : 'file').'-'.Str::lower(Str::random(16)).($ext ? '.'.$ext : '');
        $file->storeAs(BotMedia::DIR, $sys, 'public');

        $media = new BotMedia([
            'filename' => $file->getClientOriginalName(), 'extension' => $ext, 'filesize' => (int) $file->getSize(),
            'sys_filename' => $sys, 'media_type' => $mediaType,
        ]);
        $media->flow_id = $flow->id;
        $media->save();

        return ['id' => $media->id, 'url' => $media->url, 'sys_filename' => $sys, 'filename' => $media->filename, 'media_type' => $mediaType];
    }

    /** Start the flow on a conversation (restarting any current session). */
    public function triggerForConversation(BotFlow $flow, Conversation $conversation): array
    {
        if ($flow->isVoice()) {
            throw new \DomainException('This is a voice flow. It answers phone calls and can\'t run on a chat.');
        }
        if (! BotNode::where('flow_id', $flow->id)->exists()) {
            throw new \DomainException('This flow has no nodes. Add a start node in the bot builder.');
        }
        if (! BotNode::where('flow_id', $flow->id)->where('is_start_node', true)->exists()) {
            throw new \DomainException('This flow has no start node. Mark a node as the start node in the bot builder.');
        }
        $this->engine->startSession($conversation, $flow->id);

        return ['ok' => true, 'conversation_id' => $conversation->id, 'flow_id' => $flow->id];
    }

    public function transform(BotFlow $flow): array
    {
        $data = $flow->only(['id', 'business_id', 'created_by', 'name', 'description', 'trigger_type', 'trigger_keywords', 'trigger_match', 'voice', 'is_active', 'created_at', 'updated_at']);
        $data['has_draft'] = $flow->draft_updated_at !== null;
        if ($flow->isVoice()) {
            $data['phone_lines'] = PhoneLine::where('bot_flow_id', $flow->id)->where('status', PhoneLine::CONNECTED)->orderBy('created_at')->get(['id', 'name', 'number'])
                ->map(fn (PhoneLine $l) => $l->only(['id', 'name', 'number']))->all();
        }
        if ($flow->relationLoaded('nodes')) {
            $data['nodes'] = $flow->nodes->map(function (BotNode $node) {
                $row = ['id' => $node->id] + $node->only(BotNode::ATTRIBUTES);
                $row['media'] = $node->relationLoaded('media') && $node->media
                    ? $node->media->only(['id', 'filename', 'sys_filename', 'media_type']) + ['url' => $node->media->url]
                    : null;
                if (is_array($node->media_items)) {
                    $row['media_items'] = array_map(fn ($m) => $m + ['url' => BotMedia::publicUrl((string) ($m['sys_filename'] ?? ''))], $node->media_items);
                }

                return $row;
            })->values()->all();
        }
        if ($flow->relationLoaded('edges')) {
            $data['edges'] = $flow->edges->map(fn (BotEdge $e) => $e->only(['id', 'source_node_id', 'target_node_id', 'label', 'condition_value', 'sort_order']))->values()->all();
        }

        return $data;
    }

    private function graphRelations(): array
    {
        return [
            'nodes' => fn ($q) => $q->orderBy('created_at'),
            'nodes.media',
            'edges' => fn ($q) => $q->orderBy('sort_order'),
        ];
    }

    private function cleanKeywords(mixed $keywords): ?array
    {
        if (! is_array($keywords)) {
            return null;
        }
        $clean = collect($keywords)->filter(fn ($k) => is_string($k) && trim($k) !== '')
            ->map(fn ($k) => mb_substr(trim($k), 0, 100))->unique(fn ($k) => mb_strtolower($k))->values()->all();

        return $clean ?: null;
    }

    /** @return array{bot_media_id: string, sys_filename: string, filename: string, media_type: string} */
    private function persistBase64Media(BotFlow $flow, string $data, string $filename, array &$written): array
    {
        $bytes = base64_decode(preg_replace('/^data:[^;]+;base64,/', '', $data), true);
        if ($bytes === false) {
            throw new \InvalidArgumentException("Invalid media data for {$filename}.");
        }
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $base = Str::limit(preg_replace('/[^a-zA-Z0-9._-]/', '_', pathinfo($filename, PATHINFO_FILENAME)), 60, '');
        $sys = ($base !== '' ? $base : 'file').'-'.Str::lower(Str::random(16)).($ext ? '.'.$ext : '');
        Storage::disk('public')->put(BotMedia::pathFor($sys), $bytes);
        $written[] = BotMedia::pathFor($sys);

        $type = self::EXT_TO_MEDIA_TYPE[$ext] ?? 'document';
        $media = new BotMedia(['filename' => $filename, 'extension' => $ext, 'filesize' => strlen($bytes), 'sys_filename' => $sys, 'media_type' => $type]);
        $media->flow_id = $flow->id;
        $media->save();

        return ['bot_media_id' => $media->id, 'sys_filename' => $sys, 'filename' => $filename, 'media_type' => $type];
    }
}
