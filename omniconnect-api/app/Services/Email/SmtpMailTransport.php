<?php

namespace App\Services\Email;

use App\Exceptions\WhatsAppException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\Email;

/** A Symfony SMTP transport made for one connection's server and sign-in. */
class SmtpMailTransport implements MailTransport
{
    private const TIMEOUT = 20;

    public function check(EmailAccount $account): void
    {
        $this->run($account, fn (EsmtpTransport $t) => $t->start());
    }

    public function send(EmailAccount $account, Email $email): void
    {
        $this->run($account, fn (EsmtpTransport $t) => $t->send($email));
    }

    private function run(EmailAccount $account, callable $work): void
    {
        $s = $account->smtp;
        EmailAccount::guardHost($s['host'], 'SMTP');
        $transport = new EsmtpTransport($s['host'], $s['port'], $s['encryption'] === 'ssl');
        if ($s['encryption'] === 'none') {
            $transport->setAutoTls(false);
        } elseif ($s['encryption'] === 'tls') {
            $transport->setRequireTls(true);
        }
        $stream = $transport->getStream();
        if ($stream instanceof SocketStream) {
            $stream->setTimeout(self::TIMEOUT);
        }
        $transport->setUsername($s['username'])->setPassword($s['password']);
        try {
            $work($transport);
        } catch (TransportExceptionInterface $e) {
            throw new WhatsAppException(self::explain($e->getMessage(), $s['host']), null, 422);
        } finally {
            try {
                $transport->stop();
            } catch (\Throwable) {
                // already closed
            }
        }
    }

    /** Server replies can hold the address or the user name; the person gets a plain sentence. */
    private static function explain(string $error, string $host): string
    {
        $e = mb_strtolower($error);

        return match (true) {
            str_contains($e, 'authenticat') || str_contains($e, ' 535') || str_contains($e, 'username and password') => 'The SMTP server didn\'t accept this user name and password. Some providers (Gmail, Outlook) need an app password.',
            str_contains($e, 'tls') || str_contains($e, 'ssl') || str_contains($e, 'certificate') => "Could not start a secure connection with $host. Check the port and the encryption (SSL for 465, TLS for 587).",
            str_contains($e, 'connection') || str_contains($e, 'timed out') || str_contains($e, 'unable to') => "Could not reach the SMTP server $host on this port.",
            default => 'The SMTP server refused the email: '.mb_substr(preg_replace('/\s+/', ' ', $error), 0, 200),
        };
    }
}
