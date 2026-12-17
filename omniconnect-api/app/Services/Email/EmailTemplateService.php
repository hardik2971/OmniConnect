<?php

namespace App\Services\Email;

use App\Exceptions\WhatsAppException;
use App\Models\Business;
use App\Models\ChannelConnection;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\EmailTemplate;
use App\Models\Message;
use App\Models\User;
use App\Services\Inbox\ConversationService;
use App\Services\Inbox\OutboundMessageService;
use App\Support\Tenant;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/** Email templates: save, preview, send a test, and send one into an email chat. */
class EmailTemplateService
{
    public function __construct(private EmailTemplateRenderer $renderer, private MailTransport $transport) {}

    public function save(?EmailTemplate $t, array $data, User $user): EmailTemplate
    {
        $t ??= new EmailTemplate(['created_by' => $user->id]);
        $name = trim((string) ($data['name'] ?? $t->name));
        if (EmailTemplate::where('name', $name)->when($t->exists, fn ($q) => $q->whereKeyNot($t->id))->exists()) {
            throw ValidationException::withMessages(['name' => 'A template with this name already exists.']);
        }
        $t->fill([
            'name' => $name,
            'subject' => trim((string) ($data['subject'] ?? $t->subject)),
            'category' => array_key_exists('category', $data) ? $data['category'] : $t->category,
            'blocks' => array_key_exists('blocks', $data) ? EmailTemplateRenderer::clean($data['blocks']) : $t->blocks,
        ])->save();

        return $t;
    }

    public function format(EmailTemplate $t, bool $full = true): array
    {
        return ['id' => $t->id, 'name' => $t->name, 'subject' => $t->subject, 'category' => $t->category,
            'blocks' => $full ? $t->blocks : null, 'block_count' => count((array) $t->blocks),
            'created_at' => $t->created_at?->toIso8601String(), 'updated_at' => $t->updated_at?->toIso8601String()];
    }

    /** @return array{subject: string, html: string, text: string} */
    public function preview(string $subject, mixed $blocks, ?Contact $contact): array
    {
        $business = Business::find(Tenant::idOrFail());
        $values = $contact ? EmailTemplateRenderer::values($contact, $business) : EmailTemplateRenderer::sample($business);

        return $this->renderer->render($subject, EmailTemplateRenderer::clean($blocks), $values);
    }

    /** Sends the template (with sample values) to any address, through a connected mailbox. Not saved in the inbox. */
    public function test(EmailTemplate $t, ChannelConnection $c, string $to): void
    {
        if ($c->type !== Conversation::EMAIL || $c->status !== ChannelConnection::CONNECTED) {
            throw ValidationException::withMessages(['connection_id' => 'Choose a connected email channel.']);
        }
        if (! $c->isEnabled()) {
            throw new WhatsAppException('This email channel is switched off. Turn it on in Settings, Channels to send.', null, 409);
        }
        $account = EmailAccount::fromArray($c->credentials ?? []);
        $r = $this->renderer->render((string) $t->subject, (array) $t->blocks, EmailTemplateRenderer::sample(Business::find(Tenant::idOrFail())));
        $email = (new Email)->from(new Address($account->email, $account->fromName))->to($to)
            ->subject('[Test] '.$r['subject'])->text($r['text'] ?: ' ')->html($r['html']);
        $this->transport->send($account, $email);
    }

    /** Sends the template, filled in for the customer, as a message of an email chat. */
    public function sendTo(EmailTemplate $t, Conversation $c, User $user): Message
    {
        if ($c->channel !== Conversation::EMAIL) {
            throw ValidationException::withMessages(['conversation_id' => 'Email templates can only be sent in an email chat.']);
        }
        if ($c->contact?->is_blocked) {
            throw new WhatsAppException('This contact is blocked. Unblock them to send messages.', null, 400);
        }
        $r = $this->renderer->renderFor($t, $c->contact, Business::find($c->business_id));
        $message = app(OutboundMessageService::class)->sendText($c, $r['text'] !== '' ? $r['text'] : $r['subject'], $user, 'user', [
            'payload' => ['email' => ['subject' => $r['subject'], 'html' => $r['html'], 'template_id' => $t->id, 'template_name' => $t->name]],
        ]);
        if ($message->status !== 'failed') {
            app(ConversationService::class)->claimForSender($c->fresh(), $user);
        }

        return $message;
    }
}
