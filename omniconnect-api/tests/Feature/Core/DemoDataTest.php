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

    public function test_reports_a_missing_workspace(): void
    {
        $this->artisan('omniconnect:demo-data', ['--email' => 'nobody@example.com'])->assertFailed();
    }
}
