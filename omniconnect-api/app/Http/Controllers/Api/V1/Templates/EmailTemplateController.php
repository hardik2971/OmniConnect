<?php

namespace App\Http\Controllers\Api\V1\Templates;

use App\Http\Controllers\Controller;
use App\Models\ChannelConnection;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\EmailTemplate;
use App\Services\Email\EmailTemplateRenderer;
use App\Services\Email\EmailTemplateService;
use App\Services\Inbox\MessageFormatter;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /email-templates: emails made with the block builder. */
class EmailTemplateController extends Controller
{
    public function __construct(private EmailTemplateService $templates) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['search' => 'nullable|string|max:100', 'per_page' => 'nullable|integer|min:1|max:100']);
        $page = EmailTemplate::query()
            ->when(! empty($data['search']), fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', '%'.$data['search'].'%')->orWhere('subject', 'like', '%'.$data['search'].'%')))
            ->orderByDesc('updated_at')->paginate((int) ($data['per_page'] ?? 25));

        return ApiResponse::paginated($page, 'OK', fn (EmailTemplate $t) => $this->templates->format($t, false));
    }

    public function show(string $id): JsonResponse
    {
        return ApiResponse::success($this->templates->format(EmailTemplate::findOrFail($id)));
    }

    public function store(Request $request): JsonResponse
    {
        $t = $this->templates->save(null, $request->validate($this->rules(true)), $request->user());

        return ApiResponse::created($this->templates->format($t), 'Email template saved');
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $t = $this->templates->save(EmailTemplate::findOrFail($id), $request->validate($this->rules(false)), $request->user());

        return ApiResponse::success($this->templates->format($t), 'Email template saved');
    }

    public function destroy(string $id): JsonResponse
    {
        EmailTemplate::findOrFail($id)->delete();

        return ApiResponse::success(null, 'Email template deleted');
    }

    /** GET /email-templates/merge-tags */
    public function tags(): JsonResponse
    {
        return ApiResponse::success(collect(EmailTemplateRenderer::TAGS)->map(fn ($label, $tag) => ['tag' => '{{'.$tag.'}}', 'key' => $tag, 'label' => $label])->values());
    }

    /** POST /email-templates/preview — renders unsaved blocks with sample values (or a contact's). */
    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate(['subject' => 'nullable|string|max:255', 'blocks' => 'required|array', 'contact_id' => 'nullable|uuid']);
        $contact = ! empty($data['contact_id']) ? Contact::findOrFail($data['contact_id']) : null;

        return ApiResponse::success($this->templates->preview((string) ($data['subject'] ?? ''), $data['blocks'], $contact));
    }

    /** GET /email-templates/mailboxes — the connected mailboxes a test email can go out from (names only). */
    public function mailboxes(): JsonResponse
    {
        return ApiResponse::success(ChannelConnection::query()
            ->where('type', Conversation::EMAIL)->where('status', ChannelConnection::CONNECTED)->orderBy('name')->get()
            ->map(fn (ChannelConnection $c) => ['id' => $c->id, 'name' => (string) ($c->name ?: 'Email'), 'is_enabled' => $c->isEnabled()])
            ->values());
    }

    /** POST /email-templates/{id}/test-send {connection_id, to} */
    public function testSend(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['connection_id' => 'required|uuid', 'to' => 'required|email|max:191']);
        $this->templates->test(EmailTemplate::findOrFail($id), ChannelConnection::findOrFail($data['connection_id']), $data['to']);

        return ApiResponse::success(null, 'Test email sent');
    }

    /** POST /email-templates/{id}/send {conversation_id} — into an email chat, filled in for the customer. */
    public function send(Request $request, string $id, MessageFormatter $formatter): JsonResponse
    {
        $data = $request->validate(['conversation_id' => 'required|uuid']);
        $c = Conversation::with('contact')->accessibleBy($request->user())->findOrFail($data['conversation_id']);
        $m = $this->templates->sendTo(EmailTemplate::findOrFail($id), $c, $request->user());
        $payload = $formatter->formatOne($m);

        return $m->status === 'failed'
            ? ApiResponse::success($payload, $m->error_message ?: 'The email could not be sent.', 201)
            : ApiResponse::created($payload, 'Email sent');
    }

    private function rules(bool $create): array
    {
        $need = $create ? 'required' : 'sometimes|required';

        return [
            'name' => $need.'|string|max:100',
            'subject' => $need.'|string|max:255',
            'category' => 'nullable|in:marketing,utility',
            'blocks' => $need.'|array|max:'.EmailTemplateRenderer::MAX_BLOCKS,
        ];
    }
}
