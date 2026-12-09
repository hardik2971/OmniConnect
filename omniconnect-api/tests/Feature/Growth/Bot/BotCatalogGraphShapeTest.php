<?php

namespace Tests\Feature\Growth\Bot;

use App\Services\Bot\BotEngine;
use App\Services\Inbox\ConversationService;
use Tests\Feature\Growth\GrowthTestCase;

/**
 * Catalog / product steps read retailer ids from WhatsAppCloudService::graph(), which returns the
 * decoded Graph body itself (no `response` wrapper). The fake returns that real shape here.
 */
class BotCatalogGraphShapeTest extends GrowthTestCase
{
    private function runNode(array $node): array
    {
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(14)]);
        $this->business->forceFill(['catalog_id' => 'CAT-1'])->save();
        $flowId = $this->postJson('/api/v1/bot/flows', ['name' => 'Shop', 'is_active' => false], $this->authHeaders())->json('data.id');
        $this->putJson("/api/v1/bot/flows/{$flowId}/save", [
            'nodes' => [['client_id' => 'n1', 'node_type' => $node['node_type'], 'is_start_node' => true, 'position_x' => 0, 'position_y' => 0] + $node],
            'edges' => [],
        ], $this->authHeaders())->assertOk();

        $contact = $this->makeContact();
        $conversation = $this->inTenant(fn () => app(ConversationService::class)->findOrCreateForContact($contact));
        app(BotEngine::class)->startSession($conversation, $flowId);

        return array_values(array_filter(self::$sent, fn ($s) => str_contains((string) $s[0], 'Interactive')));
    }

    public function test_catalog_set_reads_retailer_ids_from_the_graph_body(): void
    {
        self::$graphResponses['/SET-1/products'] = ['data' => [['retailer_id' => 'SKU-1', 'id' => '1'], ['retailer_id' => 'SKU-2', 'id' => '2']]];

        $sent = $this->runNode(['node_type' => 'catalog', 'catalog_set_ids' => ['SET-1'], 'content_text' => 'Our bestsellers']);

        $this->assertNotEmpty($sent, 'the catalog message was not sent');
        $payload = json_encode($sent);
        $this->assertStringContainsString('SKU-1', $payload);
        $this->assertStringContainsString('SKU-2', $payload);
        $this->assertStringContainsString('product_list', $payload);
    }

    public function test_single_product_reads_retailer_id_from_the_graph_body(): void
    {
        self::$graphResponses['/PROD-9'] = ['retailer_id' => 'SKU-9', 'id' => 'PROD-9'];

        $sent = $this->runNode(['node_type' => 'product', 'product_ids' => ['PROD-9']]);

        $this->assertNotEmpty($sent, 'the product message was not sent');
        $this->assertStringContainsString('SKU-9', json_encode($sent));
    }
}
