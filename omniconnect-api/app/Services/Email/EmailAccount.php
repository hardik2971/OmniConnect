<?php

namespace App\Services\Email;

use App\Exceptions\WhatsAppException;

/**
 * The settings of one mailbox: the address mail goes out from, the SMTP server that sends it and the IMAP server it is
 * read from. Built from the connect form or from a connection's saved (encrypted) credentials.
 */
final class EmailAccount
{
    /** The fields saved in channel_connections.credentials. */
    public const FIELDS = [
        'email', 'from_name',
        'smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_username', 'smtp_password',
        'imap_host', 'imap_port', 'imap_encryption', 'imap_username', 'imap_password',
    ];

    /** ssl = TLS from the first byte (465 / 993), tls = STARTTLS (587 / 143), none = plain (only for testing servers). */
    public const ENCRYPTIONS = ['ssl', 'tls', 'none'];

    private function __construct(
        public readonly string $email,
        public readonly string $fromName,
        public readonly array $smtp,
        public readonly array $imap,
    ) {}

    /** @throws WhatsAppException 422 with a sentence the person can act on */
    public static function fromArray(array $in): self
    {
        $email = mb_strtolower(trim((string) ($in['email'] ?? '')));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 191) {
            throw new WhatsAppException('Enter the email address customers write to.', null, 422);
        }
        $server = function (string $kind, int $defaultPort) use ($in, $email): array {
            $label = strtoupper($kind);
            $host = mb_strtolower(trim((string) ($in[$kind.'_host'] ?? '')));
            if ($host === '' || ! preg_match('/^[a-z0-9.-]{1,253}$/', $host)) {
                throw new WhatsAppException("Enter the $label server, for example ".($kind === 'smtp' ? 'smtp.gmail.com' : 'imap.gmail.com').'.', null, 422);
            }
            $port = (int) ($in[$kind.'_port'] ?? 0) ?: $defaultPort;
            if ($port < 1 || $port > 65535) {
                throw new WhatsAppException("The $label port is a number from 1 to 65535.", null, 422);
            }
            $encryption = (string) ($in[$kind.'_encryption'] ?? 'ssl') ?: 'ssl';
            if (! in_array($encryption, self::ENCRYPTIONS, true)) {
                throw new WhatsAppException("Choose SSL, TLS or none for the $label server.", null, 422);
            }
            $password = (string) ($in[$kind.'_password'] ?? '');
            if ($password === '') {
                throw new WhatsAppException("Enter the $label password.", null, 422);
            }

            return ['host' => $host, 'port' => $port, 'encryption' => $encryption,
                'username' => trim((string) ($in[$kind.'_username'] ?? '')) ?: $email, 'password' => $password];
        };

        return new self($email, mb_substr(trim((string) ($in['from_name'] ?? '')), 0, 100), $server('smtp', 465), $server('imap', 993));
    }

    /** Request rules for the email fields: required when connecting a mailbox, optional when editing one. */
    public static function rules(bool $connect): array
    {
        $need = fn (string $rule) => ($connect ? 'required_if:type,email|' : '').'nullable|'.$rule;

        return [
            'email' => $need('email|max:191'),
            'from_name' => 'nullable|string|max:100',
            'smtp_host' => $need('string|max:253'), 'smtp_port' => $need('integer|between:1,65535'),
            'smtp_encryption' => 'nullable|in:'.implode(',', self::ENCRYPTIONS),
            'smtp_username' => 'nullable|string|max:191', 'smtp_password' => $need('string|max:500'),
            'imap_host' => $need('string|max:253'), 'imap_port' => $need('integer|between:1,65535'),
            'imap_encryption' => 'nullable|in:'.implode(',', self::ENCRYPTIONS),
            'imap_username' => 'nullable|string|max:191', 'imap_password' => $need('string|max:500'),
        ];
    }

    /** Ports arrive as numbers; saved settings are replaced by text fields only. */
    public static function stringPorts(array $data): array
    {
        foreach (['smtp_port', 'imap_port'] as $k) {
            if (isset($data[$k]) && is_int($data[$k])) {
                $data[$k] = (string) $data[$k];
            }
        }

        return $data;
    }

    /** What is kept (encrypted) on the connection. */
    public function toArray(): array
    {
        return ['email' => $this->email, 'from_name' => $this->fromName]
            + collect(['smtp' => $this->smtp, 'imap' => $this->imap])->flatMap(fn ($s, $kind) => collect($s)->mapWithKeys(fn ($v, $k) => [$kind.'_'.$k => $v]))->all();
    }

    /** The part after the @, used in the Message-IDs we make. */
    public function domain(): string
    {
        return substr(strrchr($this->email, '@') ?: '@localhost', 1);
    }

    /**
     * A mail server must be on the internet: a workspace must not be able to make our server talk to machines on its own
     * network (127.0.0.1, 10.x, the cloud metadata address…). Local addresses are allowed only when the server is set up so.
     *
     * @throws WhatsAppException
     */
    public static function guardHost(string $host, string $label): void
    {
        if (config('services.email_channel.allow_private_hosts')) {
            return;
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : array_merge(
            gethostbynamel($host) ?: [],
            array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'),
        );
        if (! $ips) {
            throw new WhatsAppException("The $label server $host could not be found. Check the spelling.", null, 422);
        }
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new WhatsAppException("The $label server must be reachable on the internet.", null, 422);
            }
        }
    }
}
