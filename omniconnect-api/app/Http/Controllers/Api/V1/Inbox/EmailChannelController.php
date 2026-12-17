<?php

namespace App\Http\Controllers\Api\V1\Inbox;

use App\Exceptions\WhatsAppException;
use App\Http\Controllers\Controller;
use App\Models\ChannelConnection;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\Channels\ChannelConnectionService;
use App\Services\Email\EmailAccount;
use App\Services\Email\EmailInboxService;
use App\Services\Email\MailboxClient;
use App\Services\Email\MailTransport;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The email channel: test the mail servers, read the mailbox now, show an email's HTML. */
class EmailChannelController extends Controller
{
    /**
     * POST /channels/email/test — checks sending (SMTP) and reading (IMAP) separately, so the form can say which one is
     * wrong. With connection_id, empty password fields use the saved ones.
     */
    public function test(Request $request, MailTransport $transport, MailboxClient $mailbox): JsonResponse
    {
        $data = EmailAccount::stringPorts($request->validate(['connection_id' => 'nullable|uuid'] + EmailAccount::rules(false)));
        if (! empty($data['connection_id'])) {
            $saved = ChannelConnection::where('type', Conversation::EMAIL)->where('status', ChannelConnection::CONNECTED)->findOrFail($data['connection_id']);
            $data = array_filter($data, fn ($v) => $v !== null && $v !== '') + ($saved->credentials ?? []);
        }
        try {
            $account = EmailAccount::fromArray($data);
        } catch (WhatsAppException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }
        $result = [];
        foreach (['smtp' => fn () => $transport->check($account), 'imap' => fn () => $mailbox->check($account)] as $kind => $check) {
            try {
                $check();
                $result[$kind] = ['ok' => true, 'error' => null];
            } catch (WhatsAppException $e) {
                $result[$kind] = ['ok' => false, 'error' => $e->getMessage()];
            }
        }

        return ApiResponse::success($result, $result['smtp']['ok'] && $result['imap']['ok'] ? 'Both servers answered' : 'Check the settings');
    }

    /** POST /channels/{id}/email/sync — reads the mailbox now instead of waiting for the next round. */
    public function sync(string $id, EmailInboxService $inbox, ChannelConnectionService $channels): JsonResponse
    {
        $c = ChannelConnection::where('type', Conversation::EMAIL)->where('status', ChannelConnection::CONNECTED)->findOrFail($id);
        if (! $c->isEnabled()) {
            return ApiResponse::error('This email channel is switched off. Turn it on to read new mail.', 409);
        }
        $stored = $inbox->poll($c);
        $c->refresh();

        return ApiResponse::success(['stored' => $stored, 'connection' => $channels->format($c)], $c->last_error ?: ($stored ? "$stored new email(s)" : 'No new email'));
    }

    /** GET /email/messages/{id}/html — the cleaned HTML of an email in a chat this member may open. */
    public function html(Request $request, string $id): JsonResponse
    {
        $m = Message::findOrFail($id);
        $c = Conversation::withTrashed()->accessibleBy($request->user())->findOrFail($m->conversation_id);
        if ($c->channel !== Conversation::EMAIL || empty($m->payload['email']['html'])) {
            return ApiResponse::error('This message has no email layout.', 404);
        }

        return ApiResponse::success(['html' => $m->payload['email']['html'], 'subject' => $m->payload['email']['subject'] ?? null]);
    }
}
