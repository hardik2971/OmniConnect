<?php

namespace App\Http\Controllers\Api\V1\Campaigns;

use App\Exceptions\WhatsAppException;
use App\Http\Controllers\Controller;
use App\Jobs\Campaigns\PublishSocialPost;
use App\Models\MediaUpload;
use App\Models\SocialPost;
use App\Services\Connectors\ConnectorException;
use App\Services\Connectors\MetaPagesService;
use App\Services\Social\SocialPublisher;
use App\Support\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** /social-posts */
class SocialPostController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['status' => ['nullable', Rule::in(SocialPost::STATUSES)], 'per_page' => 'nullable|integer|between:1,100'] + self::FILTERS);
        $q = $this->filtered($f)->with(['media', 'creator:id,name'])->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s));

        return ApiResponse::paginated($q->latest()->orderByDesc('id')->paginate((int) ($f['per_page'] ?? 20)), 'OK', fn ($p) => $this->format($p));
    }

    /** How many posts have each status, with the same search and channel as the list. */
    public function counts(Request $request): JsonResponse
    {
        $by = $this->filtered($request->validate(self::FILTERS))->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n);
        $counts = array_merge(array_fill_keys(SocialPost::STATUSES, 0), $by->all());

        return ApiResponse::success(['all' => array_sum($counts)] + $counts);
    }

    private const FILTERS = ['search' => 'nullable|string|max:100', 'channel' => 'nullable|in:facebook,instagram'];

    private function filtered(array $f): Builder
    {
        return SocialPost::query()
            ->when($f['search'] ?? null, fn ($q, $s) => $q->where('text', 'like', '%'.addcslashes($s, '%_\\').'%'))
            // Targets are JSON; MySQL prints it with a space after the colon, SQLite and MariaDB without.
            ->when($f['channel'] ?? null, fn ($q, $c) => $q->where(fn ($w) => $w->where('targets', 'like', '%"type":"'.$c.'"%')->orWhere('targets', 'like', '%"type": "'.$c.'"%')));
    }

    /** Places to post to, from the connected Facebook sign-in. */
    public function places(MetaPagesService $pages): JsonResponse
    {
        try {
            $rows = $pages->all();
        } catch (ConnectorException $e) {
            return ApiResponse::error($e->getMessage(), $e->status);
        } catch (WhatsAppException $e) {
            return ApiResponse::error($e->metaCode === 190 ? 'The sign-in to Facebook has ended. Connect it again.' : $e->getMessage(), 409);
        }

        return ApiResponse::success(collect($rows)->flatMap(fn ($p) => array_filter([
            ['type' => 'facebook', 'page_id' => $p['id'], 'name' => $p['name']],
            $p['instagram'] ? ['type' => 'instagram', 'page_id' => $p['id'], 'name' => $p['instagram']['username'] ?: $p['name']] : null,
        ]))->values()->all());
    }

    public function store(Request $request): JsonResponse
    {
        return $this->save($request, new SocialPost(['created_by' => $request->user()->id]), true);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $post = SocialPost::findOrFail($id);
        if (! in_array($post->status, ['draft', 'scheduled', 'failed'], true)) {
            return ApiResponse::error('A post that is out can\'t be changed here.', 409);
        }

        return $this->save($request, $post, false);
    }

    public function destroy(string $id): JsonResponse
    {
        $post = SocialPost::findOrFail($id);
        if ($post->status === 'publishing') {
            return ApiResponse::error('This post is being published. Try again in a minute.', 409);
        }
        $post->delete();

        return ApiResponse::success(null, 'Removed from this list');
    }

    /** send: draft | schedule | now */
    private function save(Request $request, SocialPost $post, bool $new): JsonResponse
    {
        $data = $request->validate([
            'text' => 'nullable|string|max:5000', 'media_id' => 'nullable|uuid', 'send' => ['required', Rule::in(['draft', 'schedule', 'now'])],
            'scheduled_at' => 'required_if:send,schedule|nullable|date|after:now',
            'targets' => 'required_unless:send,draft|array|max:20', 'targets.*.type' => ['required', Rule::in(['facebook', 'instagram'])],
            'targets.*.page_id' => 'required|string|max:40', 'targets.*.name' => 'required|string|max:255',
        ], ['targets.required_unless' => 'Choose where to post.']);
        $media = empty($data['media_id']) ? null : MediaUpload::findOrFail($data['media_id']);
        $targets = collect($data['targets'] ?? [])->unique(fn ($t) => $t['type'].$t['page_id'])->map(fn ($t) => $t + ['status' => 'waiting'])->values()->all();
        if ($data['send'] !== 'draft') {
            if (! $targets) {
                throw ValidationException::withMessages(['targets' => 'Choose where to post.']);
            }
            if ($problem = SocialPublisher::problem($data['text'] ?? null, $media?->media_type, $targets)) {
                throw ValidationException::withMessages(['text' => $problem]);
            }
        }
        $post->fill(['text' => $data['text'] ?? null, 'media_id' => $media?->id, 'targets' => $targets, 'scheduled_at' => $data['send'] === 'schedule' ? $data['scheduled_at'] : null,
            'status' => ['draft' => 'draft', 'schedule' => 'scheduled', 'now' => 'publishing'][$data['send']]])->save();
        if ($data['send'] === 'now') {
            PublishSocialPost::dispatch($post->business_id, $post->id);
        }
        $row = $this->format($post->fresh(['media', 'creator:id,name']));

        return $new ? ApiResponse::created($row, 'Saved') : ApiResponse::success($row, 'Saved');
    }

    private function format(SocialPost $p): array
    {
        return ['id' => $p->id, 'text' => $p->text, 'status' => $p->status,
            'media' => $p->media ? ['id' => $p->media->id, 'url' => $p->media->publicUrl(), 'media_type' => $p->media->media_type, 'file_name' => $p->media->original_name] : null,
            'targets' => array_map(fn ($t) => ['type' => $t['type'], 'page_id' => $t['page_id'], 'name' => $t['name'], 'status' => $t['status'] ?? 'waiting', 'error' => $t['error'] ?? null,
                'url' => ! empty($t['post_id']) && $t['type'] === 'facebook' ? 'https://www.facebook.com/'.$t['post_id'] : null], $p->targets ?? []),
            'scheduled_at' => $p->scheduled_at?->toIso8601String(), 'published_at' => $p->published_at?->toIso8601String(), 'created_by' => $p->creator?->name, 'created_at' => $p->created_at?->toIso8601String()];
    }
}
