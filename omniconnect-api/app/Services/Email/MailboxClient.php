<?php

namespace App\Services\Email;

use App\Exceptions\WhatsAppException;
use Illuminate\Container\Attributes\Bind;

/** Reads a mailbox (IMAP). Behind an interface so tests never reach a real mail server. */
#[Bind(ImapMailboxClient::class)]
interface MailboxClient
{
    /**
     * Signs in and opens the inbox.
     *
     * @throws WhatsAppException with a sentence the person can act on
     */
    public function check(EmailAccount $account): void;

    /**
     * New mail in the inbox, oldest first: every message with a UID above $afterUid, or, when $afterUid is null
     * (first read, or the server renumbered the box), the mail received since $since.
     *
     * @return array{uidvalidity: int, messages: array<int, array{uid: int, raw: ?string}>} raw is null for a message
     *                                                                                      too large to fetch
     *
     * @throws WhatsAppException
     */
    public function fetch(EmailAccount $account, ?int $afterUid, \DateTimeInterface $since, int $limit): array;
}
