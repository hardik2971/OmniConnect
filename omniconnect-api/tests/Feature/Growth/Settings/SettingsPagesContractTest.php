<?php

namespace Tests\Feature\Growth\Settings;

use App\Models\BusinessUser;
use App\Models\Team;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Growth\GrowthTestCase;

/** Settings › WhatsApp channel, Materials and Members: the exact bodies those screens send. */
class SettingsPagesContractTest extends GrowthTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createTenant(['owner']);
    }

    private function member(array $roles = ['operator'], string $name = 'Olivia Operator'): User
    {
        $u = User::create(['name' => $name, 'email' => uniqid('m').'@example.com', 'password' => 'Password123', 'is_email_verified' => true]);
        BusinessUser::create(['business_id' => $this->business->id, 'user_id' => $u->id, 'roles' => $roles, 'accepted_at' => now()]);

        return $u;
    }

    public function test_channel_business_profile_save_with_blank_industry_and_legacy_signup_industry(): void
    {
        $this->business->update(['industry' => 'E-commerce']); // sign-up value, not a Meta vertical
        $base = '/api/v1/settings/whatsapp-business-account';
        $this->getJson($base, $this->authHeaders())->assertOk()->assertJsonPath('data.vertical', 'E-commerce');

        // Channel page body (toBody): blanks are null, industry left blank.
        $body = ['about' => 'We sell shoes', 'description' => null, 'address' => null, 'email' => 'hi@shop.test', 'vertical' => null, 'websites' => ['https://shop.test']];
        $this->putJson($base, $body, $this->authHeaders())->assertOk()
            ->assertJsonPath('data.about', 'We sell shoes')
            ->assertJsonPath('data.email', 'hi@shop.test')
            ->assertJsonPath('data.websites', ['https://shop.test'])
            ->assertJsonPath('data.vertical', 'E-commerce');

        $this->putJson($base, ['vertical' => 'RETAIL', 'websites' => []] + $body, $this->authHeaders())->assertOk()->assertJsonPath('data.vertical', 'RETAIL');
        $this->putJson($base, ['vertical' => 'SHOES'] + $body, $this->authHeaders())->assertStatus(422);
        $this->putJson($base, ['websites' => ['a', 'b', 'c']] + $body, $this->authHeaders())->assertStatus(422);

        $status = $this->getJson($base.'/channel-status?cached=1', $this->authHeaders())->assertOk()->json('data');
        $this->assertTrue($status['connected']);
        $this->assertIsArray($status['issues']);
    }

    public function test_materials_crud_with_front_payloads(): void
    {
        $h = $this->authHeaders();
        $op = $this->member();
        $team = $this->inTenant(fn () => Team::create(['name' => 'Sales', 'is_default' => false]));

        // Text
        $t = $this->postJson('/api/v1/text-materials', ['title' => 'Greeting', 'content' => 'Hello there'], $h)->assertCreated()->json('data');
        $this->assertSame('Hello there', $t['content']);
        $this->patchJson("/api/v1/text-materials/{$t['id']}", ['title' => 'Greeting', 'content' => 'Hi!'], $h)->assertOk()->assertJsonPath('data.content', 'Hi!');
        $this->getJson('/api/v1/text-materials/titles', $h)->assertOk()->assertJsonPath('data.0.title', 'Greeting');

        // Notification
        $n = $this->postJson('/api/v1/notification-materials', ['title' => 'Hot lead', 'user_ids' => [$op->id, $this->user->id]], $h)->assertCreated()->json('data');
        $this->assertEqualsCanonicalizing([$op->id, $this->user->id], $n['user_ids']);

        // Contact attributes (textarea "attribute = value" lines → attributes[])
        $a = $this->postJson('/api/v1/contact-attribute-materials', ['name' => 'Gold plan', 'attributes' => [
            ['attribute' => 'plan', 'value' => 'gold'], ['attribute' => 'source', 'value' => ''],
        ]], $h)->assertCreated()->json('data');
        $this->assertSame([['attribute' => 'plan', 'value' => 'gold'], ['attribute' => 'source', 'value' => '']], $a['attributes']);

        // Team / member assignment presets
        $ta = $this->postJson('/api/v1/team-assignment-materials', ['name' => 'To sales', 'assigned_to' => $team->id, 'description' => null], $h)->assertCreated()->json('data');
        $this->assertSame('Sales', $ta['assigned_team']['name']);
        $ua = $this->postJson('/api/v1/user-assignment-materials', ['name' => 'To Olivia', 'assigned_to' => $op->id, 'description' => 'VIPs'], $h)->assertCreated()->json('data');
        $this->assertSame('Olivia Operator', $ua['assigned_user']['name']);
        $this->patchJson("/api/v1/user-assignment-materials/{$ua['id']}", ['name' => 'To Olivia', 'assigned_to' => $op->id, 'description' => null], $h)->assertOk();

        $list = $this->getJson('/api/v1/team-assignment-materials?page=1&per_page=20', $h)->assertOk();
        $this->assertSame(1, $list->json('pagination.total'));

        // Media upload + list
        Storage::fake('public');
        Storage::fake('local');
        $m = $this->post('/api/v1/media-materials/upload/image', ['file' => UploadedFile::fake()->image('logo.png', 200, 200), 'title' => 'Logo'], $h)->assertCreated()->json('data');
        $this->assertSame('Logo', $m['title']);
        $this->getJson('/api/v1/media-materials/image?per_page=60', $h)->assertOk()->assertJsonPath('data.0.title', 'Logo');
        $this->deleteJson("/api/v1/media-materials/{$m['id']}", [], $h)->assertOk();
    }

    public function test_members_edit_resends_unchanged_fields_and_disable_resend(): void
    {
        $h = $this->authHeaders();

        // Editing the owner re-sends roles ["owner"] unchanged → must not 422.
        $this->patchJson("/api/v1/users/{$this->user->id}", ['name' => 'Test Owner', 'email' => $this->user->email, 'phone' => null, 'roles' => ['owner']], $h)
            ->assertOk()->assertJsonPath('data.name', 'Test Owner')->assertJsonPath('data.is_owner', true);

        // Invite (exact dialog body), then edit roles.
        $inv = $this->postJson('/api/v1/users', ['name' => 'Ivy Invitee', 'email' => 'ivy@example.com', 'phone' => null, 'roles' => ['operator']], $h)
            ->assertCreated()->json('data');
        $this->assertSame('invited', $inv['status']);
        $this->patchJson("/api/v1/users/{$inv['id']}", ['name' => 'Ivy Invitee', 'email' => 'ivy@example.com', 'phone' => null, 'roles' => ['operator', 'automation_manager']], $h)
            ->assertOk()->assertJsonPath('data.roles', ['operator', 'automation_manager']);
        $this->postJson("/api/v1/users/{$inv['id']}/resend-invitation", [], $h)->assertOk()->assertJsonPath('data.status', 'invited');

        // A member who also belongs to another business: unchanged name re-sent → fine.
        $op = $this->member();
        $other = \App\Models\Business::create(['name' => 'Other', 'owner_user_id' => $op->id]);
        BusinessUser::create(['business_id' => $other->id, 'user_id' => $op->id, 'roles' => ['owner'], 'accepted_at' => now()]);
        $this->patchJson("/api/v1/users/{$op->id}", ['name' => 'Olivia Operator', 'email' => $op->email, 'phone' => null, 'roles' => ['operator']], $h)->assertOk();
        $this->patchJson("/api/v1/users/{$op->id}", ['name' => 'Renamed', 'roles' => ['operator']], $h)->assertStatus(422);

        // Disable / enable.
        $this->patchJson("/api/v1/users/{$op->id}", ['is_active' => false], $h)->assertOk()->assertJsonPath('data.status', 'disabled');
        $this->patchJson("/api/v1/users/{$op->id}", ['is_active' => true], $h)->assertOk()->assertJsonPath('data.status', 'active');

        $rows = $this->getJson('/api/v1/users?page=1&per_page=20&sort=name&order=asc', $h)->assertOk()->json('data');
        $this->assertCount(3, $rows);
        $this->assertIsArray($rows[0]['teams']);
    }
}
