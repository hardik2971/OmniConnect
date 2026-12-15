<?php

namespace App\Services\Channels;

use App\Exceptions\WhatsAppException;
use App\Models\ChannelConnection;

/** Direct messages of an Instagram professional account that is linked to a Facebook Page. */
class InstagramDriver extends MetaPageDriver
{
    public const TEXT_LIMIT = 1000;

    public function check(array $input): array
    {
        $page = $this->page($input);
        $account = $page['instagram_business_account'] ?? null;
        if (empty($account['id'])) {
            throw new WhatsAppException('No Instagram professional account is linked to this Page. Link it in the Page settings on Facebook first.', null, 422);
        }

        return ['external_id' => (string) $account['id'], 'name' => (string) ($account['name'] ?? $account['username'] ?? $page['name'] ?? 'Instagram'),
            'credentials' => ['page_id' => (string) $page['id'], 'access_token' => $page['token']],
            'details' => ['page_name' => $page['name'] ?? null, 'username' => $account['username'] ?? null,
                'link' => isset($account['username']) ? 'https://ig.me/m/'.$account['username'] : null]];
    }

    public function customerName(ChannelConnection $c, string $externalId): ?string
    {
        $p = $this->graph($c->secret('access_token'), 'GET', $externalId, ['fields' => 'name,username']);

        return ($p['name'] ?? '') ?: ($p['username'] ?? null);
    }

    protected function sendsFiles(): bool
    {
        return false;
    }
}
