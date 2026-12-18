<?php

namespace App\Http\Controllers\Api\V1\Contacts;

use App\Http\Controllers\Controller;
use App\Models\AdLead;
use App\Services\Analytics\AnalyticsSupport;
use App\Services\Inbox\ConversationService;
use App\Support\ApiResponse;
use App\Support\Phone;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;

/** /leads — people who wrote after tapping a click-to-WhatsApp ad or post, or filled in an Instant Form of a lead ad. */
class AdLeadController extends Controller
{
    private const EXPORT_LIMIT = 10000;

    public function index(Request $request): JsonResponse
    {
        $f = $this->filters($request);
        $mask = $this->mask($request);

        return ApiResponse::paginated($this->query($f)->paginate((int) ($f['per_page'] ?? 20)), 'OK', fn (AdLead $l) => $this->format($l, $mask));
    }

    public function export(Request $request): Response
    {
        $mask = $this->mask($request);
        $rows = $this->query($this->filters($request))->limit(self::EXPORT_LIMIT)->get()->map(fn (AdLead $l) => $this->format($l, $mask));
        $headers = array_map(fn ($k, $v) => ['key' => $k, 'label' => $v],
            ['contact_name', 'contact_phone', 'headline', 'source_type', 'source_id', 'source_url', 'referred_at'],
            ['Name', 'Phone', 'Ad', 'Source', 'Ad ID', 'Link', 'Date']);

        return response(AnalyticsSupport::toCsv($headers, $rows), 200, [
            'Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="ad-leads.csv"',
        ]);
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            'search' => 'nullable|string|max:100', 'contact_id' => 'nullable|uuid', 'source_type' => 'nullable|in:ad,post,form',
            'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d',
            'per_page' => 'nullable|integer|min:1|max:100', 'page' => 'nullable|integer|min:1',
        ]);
    }

    private function query(array $f): Builder
    {
        $tz = AnalyticsSupport::businessZone(Tenant::idOrFail());
        $q = AdLead::query()->with('contact:id,name,wa_id')
            ->when($f['contact_id'] ?? null, fn ($q, $id) => $q->where('contact_id', $id))
            ->when($f['source_type'] ?? null, fn ($q, $t) => $q->where('source_type', $t))
            ->when($f['from'] ?? null, fn ($q, $d) => $q->where('referred_at', '>=', Carbon::parse($d, $tz)->startOfDay()->utc()))
            ->when($f['to'] ?? null, fn ($q, $d) => $q->where('referred_at', '<=', Carbon::parse($d, $tz)->endOfDay()->utc()));
        if ($search = trim((string) ($f['search'] ?? ''))) {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $digits = preg_replace('/\D+/', '', $search);
            $q->where(fn ($w) => $w->where('headline', 'like', $like)->orWhere('source_id', 'like', $like)->orWhere('name', 'like', $like)->orWhere('email', 'like', $like)
                ->orWhereHas('contact', fn ($c) => $c->where(fn ($x) => $x->where('name', 'like', $like)
                    ->when($digits !== '', fn ($x) => $x->orWhere('wa_id', 'like', "%{$digits}%")))));
        }

        return $q->orderByDesc('referred_at')->orderByDesc('id');
    }

    private function format(AdLead $l, bool $mask): array
    {
        $phone = $l->contact?->plusNumber();

        return [
            'id' => $l->id, 'contact_id' => $l->contact_id, 'contact_name' => $l->contact?->name ?? $l->name, 'contact_phone' => $mask ? Phone::mask($phone ?? $l->phone) : ($phone ?? $l->phone),
            'conversation_id' => $l->conversation_id, 'source_type' => $l->source_type, 'source_id' => $l->source_id, 'source_url' => $l->source_url,
            'headline' => $l->headline, 'body' => $l->body, 'referred_at' => $l->referred_at?->toISOString(),
            // Instant Form leads: what the person filled in.
            'form_id' => $l->form_id, 'email' => $mask ? null : $l->email, 'answers' => $mask ? null : $l->answers,
        ];
    }

    private function mask(Request $request): bool
    {
        return app(ConversationService::class)->shouldMaskPhones($request->user());
    }
}
