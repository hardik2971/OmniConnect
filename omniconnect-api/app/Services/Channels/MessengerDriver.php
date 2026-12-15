<?php

namespace App\Services\Channels;

use App\Models\ChannelConnection;

/** The inbox of a Facebook Page. */
class MessengerDriver extends MetaPageDriver
{
    public const TEXT_LIMIT = 2000;

    public function check(array $input): array
    {
        $page = $this->page($input);

        return ['external_id' => (string) $page['id'], 'name' => (string) ($page['name'] ?? 'Facebook Page'),
            'credentials' => ['page_id' => (string) $page['id'], 'access_token' => $page['token']],
            'details' => ['page_name' => $page['name'] ?? null, 'link' => 'https://m.me/'.$page['id']]];
    }

    public function customerName(ChannelConnection $c, string $externalId): ?string
    {
        $p = $this->graph($c->secret('access_token'), 'GET', $externalId, ['fields' => 'first_name,last_name']);

        return trim(($p['first_name'] ?? '').' '.($p['last_name'] ?? '')) ?: null;
    }
}
