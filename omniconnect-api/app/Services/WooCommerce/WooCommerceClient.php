<?php

namespace App\Services\WooCommerce;

use App\Models\WoocommerceConnection;
use App\Support\SafeUrlFetcher;
use Illuminate\Http\Client\Response;

/** Calls a merchant's store over the WooCommerce REST API (v3) with their keys. */
class WooCommerceClient
{
    public function __construct(private SafeUrlFetcher $http) {}

    /** "shop.com/", "https://shop.com/wp-admin/…" → https://shop.com */
    public static function storeUrl(string $input): string
    {
        $url = trim($input);
        if (! preg_match('#^[a-z][a-z0-9+.-]*://#i', $url)) {
            $url = 'https://'.$url;
        }
        $p = parse_url($url) ?: [];
        // The keys travel with every request, so the connection has to be encrypted.
        if (strtolower($p['scheme'] ?? '') !== 'https' || empty($p['host']) || isset($p['user'])) {
            throw new WooCommerceException('Enter your store address. It has to start with https://.');
        }
        $path = rtrim(preg_replace('#/(wp-admin|wp-login\.php|wp-json|shop).*$#i', '', $p['path'] ?? ''), '/');

        return 'https://'.strtolower($p['host']).(isset($p['port']) ? ':'.$p['port'] : '').$path;
    }

    /** @return array{0: array, 1: Response} the decoded body and the response (for its headers) */
    public function call(WoocommerceConnection $c, string $method, string $path, array $query = [], ?array $body = null): array
    {
        $url = $c->store_url.'/wp-json/wc/v3/'.$path.($query ? '?'.http_build_query($query) : '');
        try {
            $response = $this->http->request($method, $url, $body, [
                'Authorization' => 'Basic '.base64_encode($c->consumer_key_encrypted.':'.$c->consumer_secret_encrypted),
                'Accept' => 'application/json',
            ]);
        } catch (\InvalidArgumentException $e) {
            throw new WooCommerceException($e->getMessage());
        } catch (\Throwable) {
            throw new WooCommerceException('Your store did not answer. Check the address and try again.');
        }
        $json = $response->json();
        if ($response->redirect()) {
            $host = parse_url((string) $response->header('Location'), PHP_URL_HOST);
            throw new WooCommerceException($host ? "Your store redirects to {$host}. Enter that address instead." : 'Your store redirects to another address. Enter that address instead.');
        }
        if ($response->successful() && is_array($json)) {
            return [$json, $response];
        }
        $code = is_array($json) ? (string) ($json['code'] ?? '') : '';
        throw new WooCommerceException(match (true) {
            $response->status() === 401 => 'Your store did not accept these keys. Create new ones in WooCommerce under Settings, Advanced, REST API, with Read/Write access.',
            $response->status() === 403 => 'These keys are not allowed to do that. Create keys with Read/Write access, owned by a store administrator.',
            $code === 'rest_no_route' || ($response->status() === 404 && ! is_array($json)) => 'WooCommerce was not found at this address. Check that the plugin is active and that permalinks are not set to Plain.',
            $response->successful() => 'This address did not answer like a WooCommerce store.',
            default => 'Your store answered with an error ('.$response->status().').',
        }, $response->status());
    }

    public function get(WoocommerceConnection $c, string $path, array $query = []): array
    {
        return $this->call($c, 'GET', $path, $query)[0];
    }
}
