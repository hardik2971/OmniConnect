<?php

namespace App\Services\Email;

use App\Exceptions\WhatsAppException;
use Webklex\PHPIMAP\Config;
use Webklex\PHPIMAP\Connection\Protocols\ImapProtocol;
use Webklex\PHPIMAP\IMAP;

/**
 * Reads the inbox over IMAP with webklex/php-imap's own socket protocol (pure PHP: the imap extension is not needed).
 * Mail is fetched with BODY.PEEK so it stays unread in the person's own mail program.
 */
class ImapMailboxClient implements MailboxClient
{
    /** Larger messages are skipped (attachments this big can't be kept anyway). */
    public const MAX_BYTES = 25 * 1024 * 1024;

    public function check(EmailAccount $account): void
    {
        $this->session($account, fn (ImapProtocol $p) => null);
    }

    public function fetch(EmailAccount $account, ?int $afterUid, \DateTimeInterface $since, int $limit): array
    {
        return $this->session($account, function (ImapProtocol $p, array $box) use ($afterUid, $since, $limit) {
            $params = $afterUid !== null ? ['UID', ($afterUid + 1).':*'] : ['SINCE', $since->format('d-M-Y')];
            $uids = array_map('intval', (array) $p->search($params, IMAP::ST_UID)->validatedData());
            // "n:*" always answers with the newest message, even when it is older than n.
            $uids = array_values(array_filter($uids, fn ($u) => $afterUid === null || $u > $afterUid));
            sort($uids);
            $uids = array_slice($uids, 0, $limit);
            $messages = [];
            if ($uids) {
                $sizes = (array) $p->sizes($uids, IMAP::ST_UID)->validatedData();
                $small = array_values(array_filter($uids, fn ($u) => (int) ($sizes[$u] ?? 0) <= self::MAX_BYTES));
                $bodies = $small ? (array) $p->fetch(['UID', 'BODY.PEEK[]'], $small, null, IMAP::ST_UID)->validatedData() : [];
                foreach ($uids as $uid) {
                    $raw = $bodies[$uid]['BODY[]'] ?? null;
                    $messages[] = ['uid' => $uid, 'raw' => is_string($raw) ? $raw : null];
                }
            }

            return ['uidvalidity' => (int) ($box['uidvalidity'] ?? 0), 'messages' => $messages];
        });
    }

    private function session(EmailAccount $account, callable $work): mixed
    {
        $s = $account->imap;
        EmailAccount::guardHost($s['host'], 'IMAP');
        $p = new ImapProtocol(Config::make(), true, match ($s['encryption']) {
            'ssl' => 'ssl',
            'tls' => 'starttls',
            default => false,
        });
        $p->setConnectionTimeout(20);
        try {
            try {
                $p->connect($s['host'], $s['port']);
            } catch (\Throwable) {
                throw new WhatsAppException("Could not reach the IMAP server {$s['host']} on port {$s['port']}. Check the server, the port and the encryption (SSL for 993, TLS for 143).", null, 422);
            }
            try {
                $ok = $p->login($s['username'], $s['password'])->successful();
            } catch (\Throwable) {
                $ok = false;
            }
            if (! $ok) {
                throw new WhatsAppException('The IMAP server didn\'t accept this user name and password. Some providers (Gmail, Outlook) need an app password and IMAP switched on.', null, 422);
            }
            try {
                $box = (array) $p->selectFolder('INBOX')->validatedData();
            } catch (\Throwable) {
                throw new WhatsAppException('Signed in, but the inbox could not be opened.', null, 422);
            }

            return $work($p, $box);
        } catch (WhatsAppException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new WhatsAppException('Reading the mailbox failed: '.mb_substr($e->getMessage(), 0, 200), null, 502);
        } finally {
            try {
                $p->logout();
            } catch (\Throwable) {
                // the connection is gone already
            }
        }
    }
}
