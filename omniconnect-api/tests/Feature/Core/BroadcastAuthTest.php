<?php

namespace Tests\Feature\Core;

use Illuminate\Support\Facades\Broadcast;

/** Private-channel auth must accept the Sanctum Bearer token the platform sends (not a web session). */
class BroadcastAuthTest extends CoreTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app',
            'broadcasting.connections.reverb.options' => ['host' => 'localhost', 'port' => 8080, 'scheme' => 'http', 'useTLS' => false],
        ]);
        // Channels were registered on the test default (null) driver at boot; register them on reverb too.
        require base_path('routes/channels.php');
        $this->createTenant();
    }

    public function test_bearer_token_authorizes_own_user_and_business_channels(): void
    {
        foreach (["private-user.{$this->owner->id}", "private-business.{$this->business->id}"] as $channel) {
            $this->withToken($this->token)
                ->postJson('/broadcasting/auth', ['channel_name' => $channel, 'socket_id' => '1234.5678'])
                ->assertOk()
                ->assertJsonStructure(['auth']);
        }
    }

    public function test_rejects_foreign_channels_and_missing_token(): void
    {
        $this->withToken($this->token)
            ->postJson('/broadcasting/auth', ['channel_name' => 'private-user.someone-else', 'socket_id' => '1234.5678'])
            ->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => ''])
            ->postJson('/broadcasting/auth', ['channel_name' => "private-user.{$this->owner->id}", 'socket_id' => '1234.5678'])
            ->assertUnauthorized();
    }
}
