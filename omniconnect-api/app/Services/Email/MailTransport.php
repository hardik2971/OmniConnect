<?php

namespace App\Services\Email;

use App\Exceptions\WhatsAppException;
use Illuminate\Container\Attributes\Bind;
use Symfony\Component\Mime\Email;

/** Sends mail through a connection's own SMTP server (never the app's mailer). Faked in tests. */
#[Bind(SmtpMailTransport::class)]
interface MailTransport
{
    /** @throws WhatsAppException */
    public function check(EmailAccount $account): void;

    /** @throws WhatsAppException */
    public function send(EmailAccount $account, Email $email): void;
}
