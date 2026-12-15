<?php

namespace App\Support;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Calls an address a user typed. Every hop must resolve to public IPs only, and the request is pinned to
 * the IP that was checked, so neither a redirect nor a changing DNS answer can reach the internal network.
 */
class SafeUrlFetcher
{
    private const MAX_REDIRECTS = 4;

    /**
     * GET, following redirects.
     *
     * @param  array<string, string>  $headers
     *
     * @throws \InvalidArgumentException with a message fit for the user
     */
    public function get(string $url, int $maxBytes = 3_000_000, array $headers = []): Response
    {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $response = $this->request('GET', $url, headers: $headers, maxBytes: $maxBytes);
            if (! $response->redirect() || ! $response->header('Location')) {
                return $response;
            }
            $next = $this->absolute($url, $response->header('Location'));
            // Credentials stay with the site they were meant for.
            if (parse_url($next, PHP_URL_HOST) !== parse_url($url, PHP_URL_HOST)) {
                $headers = [];
            }
            $url = $next;
        }
        throw new \InvalidArgumentException('This address redirects too many times.');
    }

    /** One request without following redirects. */
    public function request(string $method, string $url, ?array $json = null, array $headers = [], int $maxBytes = 20_000_000): Response
    {
        $pin = $this->check($url);
        $options = [
            'allow_redirects' => false,
            'progress' => function ($total, $got) use ($maxBytes) {
                if ($got > $maxBytes) {
                    throw new \InvalidArgumentException('This page is too large.');
                }
            },
        ];
        if ($pin) {
            $options['curl'] = [CURLOPT_RESOLVE => [$pin]];
        }
        $http = Http::timeout(20)->connectTimeout(8)->withOptions($options)->withUserAgent('OmniConnect/1.0')->withHeaders($headers);

        return $json === null ? $http->send($method, $url) : $http->send($method, $url, ['json' => $json]);
    }

    /** Refuses anything but http(s) to a public host. Returns the curl "host:port:ip" pin, or null for an IP address. */
    public function check(string $url): ?string
    {
        $parts = parse_url(trim($url)) ?: [];
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = trim($parts['host'] ?? '', '[]');
        if (! $host || ! in_array($scheme, ['http', 'https'], true) || isset($parts['user'])) {
            throw new \InvalidArgumentException('Enter a full web address that starts with https://.');
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $this->assertPublic($host);

            return null;
        }
        $ips = $this->resolve($host);
        if (! $ips) {
            throw new \InvalidArgumentException('This website could not be found.');
        }
        array_map($this->assertPublic(...), $ips);

        return $host.':'.($parts['port'] ?? ($scheme === 'https' ? 443 : 80)).':'.$ips[0];
    }

    /** @return list<string> */
    protected function resolve(string $host): array
    {
        return gethostbynamel($host) ?: array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6');
    }

    private function assertPublic(string $ip): void
    {
        $shared = ! str_contains($ip, ':') && (ip2long($ip) & 0xFFC00000) === ip2long('100.64.0.0'); // carrier-grade NAT
        // IPv4 written inside IPv6 can hide a private address.
        $mapped = str_contains($ip, ':') && preg_match('/\.|^::ffff:|^64:ff9b:|^2002:/i', $ip);
        if ($shared || $mapped || ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            throw new \InvalidArgumentException('This address points to a private network, which is not allowed.');
        }
    }

    private function absolute(string $base, string $location): string
    {
        if (parse_url($location, PHP_URL_SCHEME)) {
            return $location;
        }
        $b = parse_url($base);
        $origin = $b['scheme'].'://'.$b['host'].(isset($b['port']) ? ':'.$b['port'] : '');

        return match (true) {
            str_starts_with($location, '//') => $b['scheme'].':'.$location,
            str_starts_with($location, '/') => $origin.$location,
            default => $origin.rtrim(dirname($b['path'] ?? '/'), '/\\').'/'.$location,
        };
    }
}
