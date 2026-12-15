<?php

namespace App\Services\Connectors;

use App\Services\WhatsApp\WhatsAppCloudService;

/** The Facebook Pages of the person who signed in, with the Instagram account linked to each. */
class MetaPagesService
{
    public function __construct(private OAuthAccountService $accounts, private WhatsAppCloudService $graph) {}

    /** @return array<int, array{id: string, name: string, access_token: string, instagram: ?array}> */
    public function all(): array
    {
        $token = $this->accounts->token($this->accounts->accountOrFail(OAuthAccountService::META));
        $pages = [];
        $after = null;
        for ($i = 0; $i < 5; $i++) {
            $res = $this->graph->graphWithToken($token, 'GET', 'me/accounts', array_filter(['fields' => 'id,name,access_token,instagram_business_account{id,username}', 'limit' => 100, 'after' => $after]), 'Facebook did not give the list of Pages.');
            foreach ($res['data'] ?? [] as $p) {
                if (! empty($p['access_token'])) {
                    $pages[] = ['id' => (string) $p['id'], 'name' => (string) $p['name'], 'access_token' => $p['access_token'],
                        'instagram' => isset($p['instagram_business_account']['id']) ? ['id' => (string) $p['instagram_business_account']['id'], 'username' => $p['instagram_business_account']['username'] ?? null] : null];
                }
            }
            $after = isset($res['paging']['next']) ? ($res['paging']['cursors']['after'] ?? null) : null;
            if (! $after) {
                break;
            }
        }

        return $pages;
    }

    public function find(string $pageId): array
    {
        return collect($this->all())->firstWhere('id', $pageId) ?? throw new ConnectorException('This Page is not among the Pages you allowed. Connect Facebook again and tick it.', 422);
    }
}
