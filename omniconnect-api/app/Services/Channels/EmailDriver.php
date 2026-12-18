<?php

namespace App\Services\Channels;

use App\Exceptions\WhatsAppException;
use App\Models\ChannelConnection;
use App\Models\Message;
use App\Services\Email\EmailAccount;
use App\Services\Email\EmailThreading;
use App\Services\Email\MailboxClient;
use App\Services\Email\MailTransport;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * A mailbox: mail is sent through its SMTP server and read from its IMAP inbox (EmailInboxService, every few minutes).
 *
 * Besides the common outgoing message fields, send() reads:
 *   email{subject, html}  a subject starts a new thread; html (e.g. a rendered email template) replaces the plain layout,
 *   email{unsubscribe}    campaign mail: {link, one_click} adds an unsubscribe line and List-Unsubscribe headers,
 *   record                the saved Message, which gets the email's headers (subject, Message-ID…) in payload.email.
 * It returns sha1 of the Message-ID, so a reply's In-Reply-To finds the message again (see EmailThreading::key()).
 */
class EmailDriver extends ChannelDriver
{
    public const TEXT_LIMIT = 100000;

    public function __construct(private MailTransport $transport, private MailboxClient $mailbox, private EmailThreading $threading) {}

    public function check(array $input): array
    {
        $account = EmailAccount::fromArray($input);
        $this->transport->check($account);
        $this->mailbox->check($account);

        return [
            'external_id' => $account->email,
            'name' => $account->fromName !== '' ? $account->fromName : $account->email,
            'credentials' => $account->toArray(),
            'details' => ['email' => $account->email, 'smtp_host' => $account->smtp['host'], 'imap_host' => $account->imap['host'], 'provider' => 'smtp_imap'],
        ];
    }

    /** Nothing to register: the inbox is read on a schedule (see routes/console.php). */
    public function activate(ChannelConnection $c): void {}

    public function deactivate(ChannelConnection $c): void {}

    public function send(ChannelConnection $c, string $to, array $m): ?string
    {
        $account = EmailAccount::fromArray($c->credentials ?? []);
        if (! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw new WhatsAppException('This contact has no valid email address.', null, 422);
        }
        /** @var ?Message $record */
        $record = ($m['record'] ?? null) instanceof Message ? $m['record'] : null;
        $wanted = (array) ($m['email'] ?? []);
        $thread = $this->threading->forReply($record, trim((string) ($wanted['subject'] ?? '')), $account->fromName ?: (string) $c->name);

        $text = empty($m['location']) ? (string) ($m['text'] ?? '') : self::place($m['location']);
        foreach ($m['options'] ?? [] as $i => $o) {
            $text .= ($i ? "\n" : "\n\n").($i + 1).'. '.$o['title'];
        }
        $id = Str::uuid()->toString().'@'.$account->domain();
        $email = (new Email)
            ->from(new Address($account->email, $account->fromName))
            ->to($to)
            ->subject($thread['subject']);
        $headers = $email->getHeaders();
        $headers->addIdHeader('Message-ID', $id);
        try {
            if ($thread['in_reply_to']) {
                $headers->addIdHeader('In-Reply-To', $thread['in_reply_to']);
                $headers->addIdHeader('References', $thread['references']);
            }
        } catch (\Throwable) {
            // An id that doesn't follow the rules: the mail still goes, without threading.
            $headers->remove('In-Reply-To');
            $headers->remove('References');
        }
        // RFC 3834: answers made by a bot say so, so the other side's auto-reply doesn't answer back.
        if (in_array($record?->sender_type, ['bot', 'ai', 'system'], true)) {
            $headers->addTextHeader('Auto-Submitted', 'auto-replied');
        }

        $upload = $record?->media;
        if ($upload) {
            $bytes = Storage::disk($upload->disk)->get($upload->path);
            if ($bytes === null) {
                throw new WhatsAppException('The attached file could not be read. Upload it again.', null, 422);
            }
            $email->attach($bytes, $upload->original_name ?: 'file', $upload->mime_type ?: null);
        } elseif (! empty($m['media']['url'])) {
            $text = trim($text."\n\n".$m['media']['url']);
        }
        $html = trim((string) ($wanted['html'] ?? ''));
        $body = $html !== '' ? $html : self::layout($text);
        // Campaign mail: an unsubscribe link in the mail, and the headers mail programs show as "Unsubscribe".
        $unsubscribe = (array) ($wanted['unsubscribe'] ?? []);
        if (! empty($unsubscribe['link']) && ! empty($unsubscribe['one_click'])) {
            $headers->addTextHeader('List-Unsubscribe', '<'.$unsubscribe['one_click'].'>');
            $headers->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
            $text = trim($text)."\n\n--\nTo stop getting these emails, unsubscribe: ".$unsubscribe['link'];
            $body = self::withFooter($body, $unsubscribe['link']);
        }
        $email->text($text !== '' ? $text : ' ')->html($body);

        $this->transport->send($account, $email);

        if ($record) {
            $record->payload = array_merge($record->payload ?? [], ['email' => array_filter([
                'subject' => $thread['subject'], 'message_id' => $id, 'in_reply_to' => $thread['in_reply_to'],
                'references' => $thread['references'] ?: null, 'from' => $account->email, 'to' => [$to],
                'html' => $html !== '' ? $html : null,
            ]) + (array) ($record->payload['email'] ?? [])]);
        }

        return EmailThreading::hash($id);
    }

    /** Mail is read by polling, not pushed to a webhook. */
    public function events(ChannelConnection $c, array $payload): array
    {
        return [];
    }

    /** The unsubscribe line at the end of a campaign mail's HTML. */
    public static function withFooter(string $html, string $link): string
    {
        $footer = '<p style="margin:24px 0 0;padding:0 16px 16px;text-align:center;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:1.5;color:#6b7280">'
            .'To stop getting these emails, <a href="'.e($link).'" style="color:#6b7280;text-decoration:underline">unsubscribe</a>.</p>';
        $at = strripos($html, '</body>');

        return $at === false ? $html.$footer : substr($html, 0, $at).$footer.substr($html, $at);
    }

    /** The plain message as simple, readable HTML. */
    public static function layout(string $text): string
    {
        $body = nl2br(e($text), false);
        $body = preg_replace('#(https?://[^\s<]+)#', '<a href="$1">$1</a>', $body);

        return '<!DOCTYPE html><html><body style="margin:0;padding:16px;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.5;color:#1f2937">'
            .'<div style="max-width:640px">'.$body.'</div></body></html>';
    }
}
