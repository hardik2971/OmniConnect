<?php

namespace App\Services\Support;

use App\Mail\InvitationMail;
use App\Models\Business;
use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Models\User;
use App\Services\Notifications\NotificationService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Tickets a workspace opens with the OmniConnect team. Each customer message is emailed to
 * SUPPORT_EMAIL (or to every SUPPORT_AGENTS address); the team answers on the platform's /support-desk page, or another
 * help desk does through POST /support-desk/tickets/{id}/reply (shared secret).
 */
class SupportTicketService
{
    public const DISK = 'local'; // private: screenshots may show customer data

    public function open(User $user, array $data, ?UploadedFile $file): SupportTicket
    {
        $ticket = DB::transaction(function () use ($user, $data, $file) {
            Business::whereKey(Tenant::idOrFail())->lockForUpdate()->first(); // one number per ticket
            $ticket = SupportTicket::create([
                'user_id' => $user->id,
                'number' => (int) SupportTicket::query()->max('number') + 1,
                'subject' => $data['subject'],
                'category' => $data['category'] ?? 'general',
                'priority' => $data['priority'] ?? 'medium',
                'status' => 'open',
                'last_reply_at' => now(),
            ]);
            $this->addMessage($ticket, 'customer', $user, $user->name, $data['body'], $file);

            return $ticket;
        });
        $this->emailSupport($ticket, $user, $data['body'], 'New support ticket');

        return $ticket;
    }

    /** A customer reply reopens a ticket support had answered or resolved. */
    public function reply(SupportTicket $ticket, User $user, string $body, ?UploadedFile $file): SupportTicketMessage
    {
        if ($ticket->status === 'closed') {
            throw ValidationException::withMessages(['ticket' => 'This ticket is closed. Open a new one.']);
        }
        $message = DB::transaction(function () use ($ticket, $user, $body, $file) {
            $ticket->update(['status' => 'open', 'resolved_at' => null, 'last_reply_at' => now()]);

            return $this->addMessage($ticket, 'customer', $user, $user->name, $body, $file);
        });
        $this->emailSupport($ticket, $user, $body, 'New reply');

        return $message;
    }

    /** An answer from the OmniConnect team. */
    public function answer(SupportTicket $ticket, string $agentName, string $body, bool $resolve): void
    {
        Tenant::run($ticket->business_id, function () use ($ticket, $agentName, $body, $resolve) {
            DB::transaction(function () use ($ticket, $agentName, $body, $resolve) {
                $this->addMessage($ticket, 'agent', null, $agentName, $body, null);
                $ticket->update([
                    'status' => $resolve ? 'resolved' : 'pending',
                    'resolved_at' => $resolve ? now() : null, 'closed_at' => null, 'last_reply_at' => now(),
                ]);
            });
            if (! $ticket->user_id) {
                return;
            }
            $path = '/help/tickets/details?id='.$ticket->id;
            app(NotificationService::class)->notify($ticket->business_id, [$ticket->user_id], 'system',
                "Support answered ticket #{$ticket->number}", $ticket->subject, ['link' => $path]);
            $this->mail($ticket->user?->email, new InvitationMail("Ticket #{$ticket->number}: {$ticket->subject}", 'Support has answered your ticket', $body,
                rtrim((string) config('services.frontend_url'), '/').$path, 'Open the ticket'));
        });
    }

    public function close(SupportTicket $ticket): void
    {
        $ticket->update(['status' => 'closed', 'closed_at' => now()]);
    }

    private function addMessage(SupportTicket $ticket, string $authorType, ?User $user, ?string $name, string $body, ?UploadedFile $file): SupportTicketMessage
    {
        $attachment = [];
        if ($file) {
            $path = $file->store("support-tickets/{$ticket->business_id}/{$ticket->id}", self::DISK);
            if (! $path) {
                throw ValidationException::withMessages(['attachment' => 'The file could not be saved. Please try again.']);
            }
            $attachment = [
                'attachment_path' => $path, 'attachment_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                'attachment_mime' => $file->getMimeType(), 'attachment_size' => $file->getSize(),
            ];
        }

        return SupportTicketMessage::create([
            'business_id' => $ticket->business_id, 'support_ticket_id' => $ticket->id, 'user_id' => $user?->id,
            'author_type' => $authorType, 'author_name' => $name, 'body' => $body,
        ] + $attachment);
    }

    private function emailSupport(SupportTicket $ticket, User $user, string $body, string $heading): void
    {
        $business = Business::find($ticket->business_id);
        $this->mail(config('services.support.email') ?: config('services.support.agents'), new InvitationMail("[Ticket #{$ticket->number}] {$ticket->subject}", $heading,
            "Workspace: {$business?->name} ({$business?->business_code})\nFrom: {$user->name} <{$user->email}>\nCategory: {$ticket->category}\nPriority: {$ticket->priority}\nTicket id: {$ticket->id}\n\n{$body}",
            rtrim((string) config('services.frontend_url'), '/').'/support-desk/details?id='.$ticket->id, 'Answer the ticket'));
    }

    /** Mail problems never lose the ticket: it is already saved. */
    private function mail(string|array|null $to, InvitationMail $mail): void
    {
        if (! $to) {
            return;
        }
        try {
            Mail::to($to)->send($mail);
        } catch (\Throwable $e) {
            Log::error('Support ticket mail failed', ['error' => $e->getMessage()]);
        }
    }

    public function download(SupportTicketMessage $message): StreamedResponse|JsonResponse
    {
        $disk = Storage::disk(self::DISK);
        if (! $disk->exists($message->attachment_path)) {
            return ApiResponse::error('The file is no longer available.', 404);
        }

        return $disk->download($message->attachment_path, $message->attachment_name, ['X-Content-Type-Options' => 'nosniff']);
    }

    /** The same ticket with who sent it, for the OmniConnect team. */
    public function formatForDesk(SupportTicket $t, bool $withMessages = false): array
    {
        return $this->format($t, $withMessages) + [
            'requester_email' => $t->user?->email,
            'workspace' => ['name' => $t->business?->name, 'code' => $t->business?->business_code],
        ];
    }

    public function format(SupportTicket $t, bool $withMessages = false): array
    {
        $data = $t->only(['id', 'number', 'subject', 'category', 'priority', 'status']) + [
            'requested_by' => $t->user?->name,
            'last_reply_at' => $t->last_reply_at?->toIso8601String(),
            'created_at' => $t->created_at?->toIso8601String(),
        ];
        if ($withMessages) {
            $data['messages'] = $t->messages->map(fn (SupportTicketMessage $m) => [
                'id' => $m->id,
                'author_type' => $m->author_type,
                'author_name' => $m->author_name,
                'body' => $m->body,
                'attachment' => $m->attachment_path ? ['name' => $m->attachment_name, 'mime' => $m->attachment_mime, 'size' => $m->attachment_size] : null,
                'created_at' => $m->created_at?->toIso8601String(),
            ])->all();
        }

        return $data;
    }
}
