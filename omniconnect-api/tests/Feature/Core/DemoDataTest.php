<?php

namespace Tests\Feature\Core;

use App\Models\Appointment;
use App\Models\BotFlow;
use App\Models\BotNode;
use App\Models\Business;
use App\Models\Campaign;
use App\Models\CampaignContact;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Deal;
use App\Models\Message;
use App\Models\Order;
use App\Models\User;
use App\Support\Tenant;
use Database\Seeders\Growth\ChatbotTemplateSeeder;

class DemoDataTest extends CoreTestCase
{
    public function test_fills_an_empty_workspace_with_fictitious_data_only(): void
    {
        $this->seed(ChatbotTemplateSeeder::class);
        $this->artisan('omniconnect:demo-account', ['--email' => 'demo@omniconnect.test', '--password' => 'Demo@12345', '--business' => 'Lumen Living'])->assertSuccessful();
        $this->artisan('omniconnect:demo-data', ['--email' => 'demo@omniconnect.test'])->assertSuccessful();

        $business = Business::where('name', 'Lumen Living')->firstOrFail();
        $count = fn (string $model) => $model::withoutGlobalScopes()->where('business_id', $business->id)->count();
        $this->assertSame(24, $count(Contact::class));
        $this->assertSame(4, $count(BotFlow::class));
        $this->assertSame(72, $count(CampaignContact::class), "three sent campaigns, each to all 24 contacts");
        $this->assertGreaterThan(8, $count(BotNode::class), 'the chatbots copy the steps of the bundled templates');
        $this->assertSame(14, $count(Conversation::class));
        $this->assertSame(30, $count(Message::class));
        $this->assertSame(5, $count(Campaign::class));
        $this->assertSame(9, $count(Deal::class));
        $this->assertSame(8, $count(Order::class));
        $this->assertSame(6, $count(Appointment::class));

        // Fictitious contact details only: 555-01xx numbers and example.com addresses.
        foreach (Contact::withoutGlobalScopes()->where('business_id', $business->id)->get() as $c) {
            $this->assertMatchesRegularExpression('/^120255501\d\d$/', $c->wa_id);
            $this->assertStringEndsWith('@example.com', $c->email);
        }
        $this->assertSame(2, User::where('email', 'like', '%.demo@example.com')->count());
    }

    public function test_refuses_a_workspace_that_already_has_contacts(): void
    {
        $this->artisan('omniconnect:demo-account', ['--email' => 'demo@omniconnect.test'])->assertSuccessful();
        $this->artisan('omniconnect:demo-data', ['--email' => 'demo@omniconnect.test'])->assertSuccessful();

        $this->artisan('omniconnect:demo-data', ['--email' => 'demo@omniconnect.test'])->assertFailed();
        $this->assertSame(24, Contact::withoutGlobalScopes()->count());
    }

    public function test_reset_refreshes_a_sample_workspace(): void
    {
        $this->seed(ChatbotTemplateSeeder::class);
        $this->artisan('omniconnect:demo-account', ['--email' => 'demo@omniconnect.test'])->assertSuccessful();
        $this->artisan('omniconnect:demo-data', ['--email' => 'demo@omniconnect.test'])->assertSuccessful();
        $business = Business::where('owner_user_id', User::where('email', 'demo@omniconnect.test')->value('id'))->firstOrFail();
        // What a visitor might add, plus data that has aged two weeks.
        Tenant::run($business->id, fn () => Contact::create(['name' => 'Visitor test', 'phone' => '9999999999']));
        Campaign::withoutGlobalScopes()->where('business_id', $business->id)->update(['created_at' => now()->subWeeks(2)]);

        $this->artisan('omniconnect:demo-data', ['--email' => 'demo@omniconnect.test', '--reset' => true])->assertSuccessful();

        $count = fn (string $model) => $model::withoutGlobalScopes()->where('business_id', $business->id)->count();
        $this->assertSame(24, $count(Contact::class));
        $this->assertSame(0, Contact::withoutGlobalScopes()->where('name', 'Visitor test')->count());
        $this->assertSame(5, $count(Campaign::class));
        $this->assertSame(72, $count(CampaignContact::class));
        $this->assertSame(14, $count(Conversation::class));
        $this->assertSame(30, $count(Message::class));
        $this->assertSame(4, $count(BotFlow::class));
        $this->assertSame(9, $count(Deal::class));
        $this->assertSame(8, $count(Order::class));
        $this->assertSame(6, $count(Appointment::class));
        $this->assertSame(0, Campaign::withoutGlobalScopes()->where('created_at', '<', now()->subWeek())->where('status', 'draft')->count(), 'dates are fresh again');
        $this->assertTrue(Campaign::withoutGlobalScopes()->where('status', 'scheduled')->where('scheduled_at', '>', now())->exists(), 'the scheduled campaign is in the future again');
        $this->assertSame(2, User::where('email', 'like', '%.demo@example.com')->count());
    }

    public function test_reset_refuses_a_workspace_it_did_not_fill(): void
    {
        $this->artisan('omniconnect:demo-account', ['--email' => 'demo@omniconnect.test'])->assertSuccessful();
        $business = Business::where('owner_user_id', User::where('email', 'demo@omniconnect.test')->value('id'))->firstOrFail();
        Tenant::run($business->id, fn () => Contact::create(['name' => 'Real customer', 'phone' => '9999999999']));

        $this->artisan('omniconnect:demo-data', ['--email' => 'demo@omniconnect.test', '--reset' => true])->assertFailed();
        $this->assertSame(1, Contact::withoutGlobalScopes()->where('business_id', $business->id)->count());
    }

    public function test_reset_on_an_empty_workspace_just_fills_it(): void
    {
        $this->artisan('omniconnect:demo-account', ['--email' => 'demo@omniconnect.test'])->assertSuccessful();
        $this->artisan('omniconnect:demo-data', ['--email' => 'demo@omniconnect.test', '--reset' => true])->assertSuccessful();
        $this->assertSame(24, Contact::withoutGlobalScopes()->count());
    }

    public function test_reports_a_missing_workspace(): void
    {
        $this->artisan('omniconnect:demo-data', ['--email' => 'nobody@example.com'])->assertFailed();
    }
}
