<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\Appointment;
use App\Models\Business;
use App\Models\BusinessUser;
use App\Models\BotFlow;
use App\Models\ChatbotTemplate;
use App\Models\Campaign;
use App\Models\CampaignContact;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Deal;
use App\Models\Message;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\Product;
use App\Models\StaffMember;
use App\Models\Tag;
use App\Models\Team;
use App\Models\TeamUser;
use App\Models\User;
use App\Services\Bot\BotService;
use App\Services\Crm\PipelineService;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Fills one workspace with fictitious sample data (a home-decor store) so every screen has something to show:
 * contacts, tags, chats on several channels, campaigns, chatbots, a deals pipeline, products, orders and bookings.
 *
 * It only runs on a workspace that has no contacts yet, so it can never mix sample data into a real workspace.
 * --reset first deletes the sample data (and anything added since: contacts, chats, campaigns, chatbots, deals,
 * products, orders, bookings, tags) and adds it again with fresh dates. It refuses any workspace that does not
 * hold the sample teammates, so it only ever clears a workspace this command filled.
 * Phone numbers use the 555-01xx range reserved for fiction and every e-mail address uses example.com.
 * Nothing is sent: no channel is connected and no message goes out.
 */
class DemoData extends Command
{
    protected $signature = 'omniconnect:demo-data
        {--email=demo@omniconnect.test : Owner of the workspace to fill (create it first with omniconnect:demo-account)}
        {--reset : Delete the sample data of a workspace this command filled, then add it again with fresh dates}';

    /** Sample teammates: their membership marks a workspace this command filled. */
    private const TEAMMATES = ['arjun.demo@example.com', 'sara.demo@example.com'];

    /** Tables cleared by --reset, children first. Messages, campaign recipients, order items and chatbot steps go with their parents. */
    private const RESET_TABLES = ['campaigns', 'conversations', 'orders', 'appointments', 'staff_members', 'deals', 'products', 'bot_flows', 'contacts', 'tags'];

    protected $description = 'Fill an empty workspace with fictitious sample data for demos and screenshots';

    private CarbonImmutable $now;

    /** @var array<string, Contact> */
    private array $contacts = [];

    /** @var array<string, Tag> */
    private array $tags = [];

    /** @var array<string, User> */
    private array $people = [];

    public function handle(PipelineService $pipelines, BotService $bots): int
    {
        $owner = User::where('email', strtolower((string) $this->option('email')))->first();
        $business = $owner ? Business::where('owner_user_id', $owner->id)->first() : null;
        if (! $business) {
            $this->error('No workspace found for that e-mail. Create it first: php artisan omniconnect:demo-account');

            return self::FAILURE;
        }
        $hasContacts = Contact::withoutGlobalScopes()->where('business_id', $business->id)->exists();
        if ($this->option('reset') && $hasContacts) {
            $isSample = BusinessUser::where('business_id', $business->id)
                ->whereIn('user_id', User::whereIn('email', self::TEAMMATES)->select('id'))->exists();
            if (! $isSample) {
                $this->error("The workspace \"{$business->name}\" was not filled by this command, so --reset leaves it untouched.");

                return self::FAILURE;
            }
            DB::transaction(function () use ($business) {
                foreach (self::RESET_TABLES as $table) {
                    DB::table($table)->where('business_id', $business->id)->delete();
                }
            });
        } elseif ($hasContacts) {
            $this->error("The workspace \"{$business->name}\" already has contacts. Sample data is only added to an empty workspace (use --reset to refresh a sample workspace).");

            return self::FAILURE;
        }

        $this->now = CarbonImmutable::now();
        Tenant::run($business->id, function () use ($business, $owner, $pipelines, $bots) {
            DB::transaction(function () use ($business, $owner, $pipelines, $bots) {
                $business->update(['timezone' => $business->timezone ?: 'Asia/Kolkata', 'crm_currency' => 'INR', 'industry' => $business->industry ?: 'Retail']);
                $this->people = ['owner' => $owner] + $this->teammates($business);
                $this->tagsAndContacts($owner);
                $this->chats();
                $this->campaigns($owner);
                $this->chatbots($bots, $owner);
                $this->deals($pipelines, $owner);
                $this->commerce($owner);
                $this->bookings($owner);
            });
        });

        $this->info("Sample data added to \"{$business->name}\": ".count($this->contacts).' contacts, chats, campaigns, chatbots, deals, orders and bookings.');

        return self::SUCCESS;
    }

    /** Two teammates (no password they could sign in with) so chats and deals have different owners. */
    private function teammates(Business $business): array
    {
        $out = [];
        $sales = Team::firstOrCreate(['name' => 'Sales'], ['color' => 'green', 'description' => 'Leads from ads and the website']);
        $support = Team::firstOrCreate(['name' => 'Support'], ['color' => 'blue', 'description' => 'Orders, returns and questions']);
        foreach ([['arjun', 'Arjun Mehta', Role::Operator, $sales], ['sara', 'Sara Khan', Role::Operator, $support]] as [$key, $name, $role, $team]) {
            $user = User::firstOrCreate(['email' => "$key.demo@example.com"], [
                'name' => $name, 'password' => Str::random(40), 'is_active' => true, 'is_email_verified' => true, 'current_business_id' => $business->id,
            ]);
            BusinessUser::firstOrCreate(['business_id' => $business->id, 'user_id' => $user->id], [
                'roles' => [$role->value], 'is_active' => true, 'accepted_at' => $this->now->subDays(20),
            ]);
            TeamUser::firstOrCreate(['team_id' => $team->id, 'user_id' => $user->id]);
            $out[$key] = $user;
        }

        return $out;
    }

    private function tagsAndContacts(User $owner): void
    {
        foreach ([['VIP', 'amber'], ['Hot lead', 'red'], ['Repeat buyer', 'green'], ['Wholesale', 'purple'], ['Needs follow-up', 'blue']] as [$name, $color]) {
            $this->tags[$name] = Tag::create(['name' => $name, 'color' => $color, 'created_by' => $owner->id]);
        }

        $rows = [
            // key, name, company, stage, source, tags, days since created
            ['priya', 'Priya Sharma', null, 'customer', 'whatsapp', ['VIP', 'Repeat buyer'], 40],
            ['rahul', 'Rahul Kapoor', null, 'lead', 'instagram', ['Hot lead'], 3],
            ['meera', 'Meera Joshi', null, 'opportunity', 'messenger', ['Needs follow-up'], 9],
            ['vikram', 'Vikram Singh', 'Singh Interiors', 'customer', 'email', ['Wholesale'], 60],
            ['ananya', 'Ananya Rao', null, 'lead', 'webchat', [], 1],
            ['kabir', 'Kabir Malhotra', 'Urban Nest Cafe', 'opportunity', 'whatsapp', ['Wholesale', 'Hot lead'], 12],
            ['isha', 'Isha Verma', null, 'customer', 'whatsapp', ['Repeat buyer'], 75],
            ['rohan', 'Rohan Desai', null, 'lead', 'telegram', [], 5],
            ['neha', 'Neha Iyer', null, 'customer', 'instagram', ['VIP'], 33],
            ['aditya', 'Aditya Nair', 'Nair Homes', 'opportunity', 'sms', ['Wholesale'], 18],
            ['sana', 'Sana Qureshi', null, 'lead', 'whatsapp', ['Needs follow-up'], 2],
            ['dev', 'Dev Patel', null, 'customer', 'whatsapp', [], 50],
            ['tara', 'Tara Menon', null, 'lead', 'instagram', ['Hot lead'], 4],
            ['arnav', 'Arnav Bose', null, 'customer', 'messenger', ['Repeat buyer'], 90],
            ['kavya', 'Kavya Reddy', 'Studio Kavya', 'opportunity', 'email', [], 14],
            ['yash', 'Yash Agarwal', null, 'lead', 'whatsapp', [], 6],
            ['zoya', 'Zoya Ahmed', null, 'customer', 'webchat', ['VIP'], 27],
            ['nikhil', 'Nikhil Gupta', null, 'lead', 'sms', [], 8],
            ['riya', 'Riya Chatterjee', null, 'customer', 'whatsapp', ['Repeat buyer'], 55],
            ['manav', 'Manav Shah', 'Shah Hospitality', 'opportunity', 'whatsapp', ['Wholesale', 'VIP'], 22],
            ['diya', 'Diya Kulkarni', null, 'lead', 'instagram', [], 3],
            ['omar', 'Omar Siddiqui', null, 'customer', 'telegram', [], 38],
            ['pooja', 'Pooja Bhatt', null, 'lead', 'whatsapp', ['Needs follow-up'], 7],
            ['karan', 'Karan Thakur', null, 'customer', 'email', [], 65],
        ];
        foreach ($rows as $i => [$key, $name, $company, $stage, $source, $tags, $age]) {
            // 555-0100 … 555-0199 is reserved for fiction.
            $local = sprintf('20255501%02d', $i + 10);
            $contact = Contact::create([
                'name' => $name, 'company' => $company, 'country_code' => '1', 'phone' => $local, 'wa_id' => '1'.$local,
                'email' => Str::slug($name, '.').'@example.com', 'source' => $source, 'lifecycle_stage' => $stage,
                'allow_campaign' => true, 'created_by' => $owner->id,
                'attributes' => ['city' => ['Mumbai', 'Pune', 'Bengaluru', 'Delhi', 'Jaipur', 'Kochi'][$i % 6]],
                'created_at' => $this->now->subDays($age), 'updated_at' => $this->now->subDays(max(0, $age - 1)),
            ]);
            $contact->tags()->sync(array_map(fn ($t) => $this->tags[$t]->id, $tags));
            $this->contacts[$key] = $contact;
        }
    }

    /** Conversations on every channel, with a short believable thread each. */
    private function chats(): void
    {
        $threads = [
            // contact, channel, status, assignee, minutes ago of the last message, unread, tags, messages [direction, sender, text]
            ['priya', 'whatsapp', 'open', 'arjun', 2, 2, ['VIP'], [
                ['in', 'contact', 'Hi! Saw your ad for the linen cushion covers. Do you have them in sage green?'],
                ['out', 'bot', 'Yes, the sage green set is in stock: 2 covers for ₹1,290. Would you like the link to order?'],
                ['in', 'contact', 'Yes please, and can it reach Pune by Friday?'],
            ]],
            ['rahul', 'instagram', 'open', null, 9, 1, ['Hot lead'], [
                ['in', 'contact', 'Is cash on delivery available for the ceramic vase?'],
            ]],
            ['meera', 'messenger', 'pending', 'sara', 26, 0, [], [
                ['in', 'contact', 'What is the price for the sand coloured throw?'],
                ['out', 'user', 'Hi Meera, the sand throw is ₹1,850. It is 100% cotton and machine washable.'],
                ['in', 'contact', 'Great, I will check with my husband and get back.'],
            ]],
            ['vikram', 'email', 'open', 'arjun', 55, 1, ['Wholesale'], [
                ['in', 'contact', 'Re: Order 2291 — could you share a quote for 40 more cushion sets for a hotel project?'],
            ]],
            ['ananya', 'webchat', 'open', null, 70, 1, [], [
                ['in', 'contact', 'Hello, do you ship to Kochi?'],
                ['out', 'bot', 'We ship across India in 3–6 days. Shipping is free above ₹999.'],
            ]],
            ['kabir', 'whatsapp', 'open', 'arjun', 130, 0, ['Wholesale'], [
                ['in', 'contact', 'We are opening a second café next month. Can you do bulk table runners?'],
                ['out', 'user', 'Absolutely, Kabir. For 30+ pieces we offer 18% off. I have shared the catalogue.'],
                ['in', 'contact', 'Perfect, can we get on a call tomorrow at 11?'],
                ['out', 'user', 'Booked! You will get a reminder an hour before.'],
            ]],
            ['rohan', 'telegram', 'open', null, 180, 1, [], [
                ['in', 'contact', 'Do you have a store in Mumbai I can visit?'],
            ]],
            ['sana', 'whatsapp', 'open', 'sara', 240, 0, [], [
                ['in', 'contact', 'My order arrived with one cover missing 😕'],
                ['out', 'user', 'So sorry, Sana! A replacement is on its way and will reach you by Thursday.'],
                ['in', 'contact', 'Thank you for the quick help!'],
            ]],
            ['aditya', 'sms', 'pending', 'arjun', 360, 0, [], [
                ['out', 'user', 'Hi Aditya, your sample kit has been dispatched. Tracking: LL-48213.'],
                ['in', 'contact', 'Received, thanks. Will confirm the order this week.'],
            ]],
            ['neha', 'instagram', 'resolved', 'sara', 600, 0, [], [
                ['in', 'contact', 'Can I exchange the cushion size from 16 to 18 inch?'],
                ['out', 'user', 'Sure, Neha. I have created the exchange, the pickup is tomorrow.'],
                ['in', 'contact', 'Lovely, thanks 🙏'],
            ]],
            ['tara', 'instagram', 'open', null, 900, 1, ['Hot lead'], [
                ['in', 'contact', 'Love the terracotta planters! Any festive offer?'],
            ]],
            ['dev', 'whatsapp', 'resolved', 'arjun', 1500, 0, [], [
                ['in', 'contact', 'Payment done for order #1048'],
                ['out', 'bot', 'Thank you, Dev! Payment of ₹3,480 received. Your order ships today.'],
            ]],
            ['zoya', 'webchat', 'resolved', 'sara', 2900, 0, [], [
                ['in', 'contact', 'How do I care for the jute rug?'],
                ['out', 'user', 'Vacuum it weekly and spot clean with a damp cloth. Avoid soaking it.'],
            ]],
            ['manav', 'whatsapp', 'open', 'arjun', 4300, 0, ['VIP'], [
                ['in', 'contact', 'Can you send the final proposal for the 12-room refresh?'],
                ['out', 'user', 'Sending it today with the fabric swatches, Manav.'],
            ]],
        ];

        foreach ($threads as [$key, $channel, $status, $assignee, $minutesAgo, $unread, $tags, $messages]) {
            $contact = $this->contacts[$key];
            $last = $this->now->subMinutes($minutesAgo);
            $first = $last->subMinutes(4 * (count($messages) - 1));
            $lastIn = collect($messages)->where(0, 'in')->keys()->last();
            $conversation = Conversation::create([
                'contact_id' => $contact->id, 'channel' => $channel, 'status' => $status,
                'assignee_id' => $assignee ? $this->people[$assignee]->id : null, 'assigned_at' => $assignee ? $first : null,
                'unread_count' => $unread, 'is_bot_active' => false,
                'last_message_preview' => Str::limit(end($messages)[2], 80), 'last_message_at' => $last,
                'last_inbound_at' => $lastIn !== null ? $first->addMinutes(4 * $lastIn) : null,
                'window_expires_at' => $lastIn !== null ? $first->addMinutes(4 * $lastIn)->addHours(24) : null,
                'first_response_at' => count($messages) > 1 ? $first->addMinutes(4) : null,
                'resolved_at' => $status === 'resolved' ? $last->addMinutes(5) : null,
                'created_at' => $first, 'updated_at' => $last,
            ]);
            $conversation->tags()->sync(array_map(fn ($t) => $this->tags[$t]->id, $tags));
            foreach ($messages as $i => [$direction, $sender, $text]) {
                $at = $first->addMinutes(4 * $i);
                Message::create([
                    'conversation_id' => $conversation->id, 'direction' => $direction === 'in' ? 'inbound' : 'outbound', 'type' => 'text',
                    'text' => $text, 'sender_type' => $sender, 'sender_id' => $sender === 'user' ? ($this->people[$assignee ?? 'owner']->id) : null,
                    'status' => $direction === 'in' ? 'received' : 'read', 'sent_at' => $at,
                    'delivered_at' => $direction === 'out' ? $at->addSeconds(3) : null, 'read_at' => $direction === 'out' ? $at->addMinutes(1) : null,
                    'created_at' => $at, 'updated_at' => $at,
                ]);
            }
            $contact->update(['last_message_at' => $last]);
        }
    }

    private function campaigns(User $owner): void
    {
        // Sent campaigns reached every sample contact; per recipient: [read, delivered only, sent only, failed].
        $rows = [
            ['Diwali sale: 25% off cushions', 'whatsapp', 'sent', 18, [17, 5, 0, 2]],
            ['New arrivals: monsoon collection', 'email', 'sent', 9, [9, 12, 2, 1]],
            ['Cart reminder: free shipping today', 'sms', 'sent', 4, [0, 20, 3, 1]],
            ['Year-end clearance preview', 'whatsapp', 'scheduled', -3, null],
            ['Wholesale catalogue 2027', 'email', 'draft', null, null],
        ];
        foreach ($rows as [$name, $channel, $status, $daysAgo, $split]) {
            $when = $daysAgo === null ? null : $this->now->subDays($daysAgo)->setTime(10, 30);
            $outcomes = $split ? array_merge(array_fill(0, $split[0], 'read'), array_fill(0, $split[1], 'delivered'), array_fill(0, $split[2], 'sent'), array_fill(0, $split[3], 'failed')) : [];
            $total = $status === 'draft' ? 0 : count($this->contacts);
            $failed = count(array_keys($outcomes, 'failed'));
            $read = $split[0] ?? 0;
            $delivered = $read + ($split[1] ?? 0);
            $sent = count($outcomes) - $failed;
            $campaign = Campaign::create([
                'user_id' => $owner->id, 'name' => $name, 'channel' => $channel, 'campaign_type' => 'broadcast', 'audience_type' => 'all_contacts',
                'message_body' => "Hi {{name}}, {$name}. Shop now at lumenliving.example.com",
                'email_subject' => $channel === 'email' ? $name : null,
                'schedule_type' => $status === 'scheduled' ? 'scheduled' : 'now', 'scheduled_at' => $status === 'scheduled' ? $when : null,
                'timezone' => 'Asia/Kolkata', 'status' => $status,
                'published_at' => $status === 'sent' ? $when : null, 'started_at' => $status === 'sent' ? $when : null,
                'completed_at' => $status === 'sent' ? $when?->addMinutes(12) : null,
                'total_recipients' => $total, 'sent_count' => $sent, 'delivered_count' => $delivered, 'read_count' => $read, 'failed_count' => $failed,
                'created_at' => $when?->subDay() ?? $this->now->subHours(5), 'updated_at' => $when ?? $this->now->subHours(5),
            ]);
            foreach (array_values($this->contacts) as $i => $contact) {
                $outcome = $outcomes[$i] ?? null;
                if (! $outcome) {
                    continue;
                }
                $at = $when->addSeconds(20 * $i);
                CampaignContact::create([
                    'campaign_id' => $campaign->id, 'contact_id' => $contact->id, 'status' => $outcome,
                    'sent_at' => $outcome === 'failed' ? null : $at,
                    'delivered_at' => in_array($outcome, ['delivered', 'read'], true) ? $at->addSeconds(4) : null,
                    'read_at' => $outcome === 'read' ? $at->addMinutes(7 + $i) : null,
                    'failed_at' => $outcome === 'failed' ? $at : null,
                    'error_message' => $outcome === 'failed' ? 'The number is not on '.($channel === 'email' ? 'this mail server' : 'this channel').'.' : null,
                ]);
            }
        }
    }

    /** Each chatbot copies the steps of a bundled template (seeded by GrowthSeeder), so the builder opens a real flow. */
    private function chatbots(BotService $bots, User $owner): void
    {
        foreach ([
            ['welcome-bot', 'Welcome and menu', 'Greets new chats and offers Shop, Track order and Talk to us.', 'hi,hello,menu', true],
            ['lead-qualification', 'Wholesale enquiry', 'Collects company, city and quantity, then hands the chat to Sales.', 'wholesale,bulk', true],
            ['faq-bot', 'Shipping and returns FAQ', 'Answers delivery, returns and payment questions.', 'shipping,returns,delivery', true],
            ['feedback-bot', 'Order feedback', 'Asks buyers to rate their order after delivery.', 'feedback', false],
        ] as [$slug, $name, $description, $keywords, $active]) {
            $graph = ChatbotTemplate::where('slug', $slug)->value('flow') ?? [];
            $saved = $bots->import([
                'name' => $name, 'description' => $description, 'trigger_type' => 'keyword',
                'trigger_keywords' => explode(',', $keywords), 'trigger_match' => 'contains',
                // Same shape the platform sends when a template is picked: the template's node id becomes client_id.
                'nodes' => array_map(function (array $n) {
                    $n['client_id'] = $n['id'];
                    unset($n['id']);
                    $n['is_start_node'] = (bool) ($n['is_start_node'] ?? false);

                    return $n;
                }, $graph['nodes'] ?? []),
                'edges' => array_values(array_map(fn (array $e, int $i) => [
                    'source_node_id' => $e['source_node_id'], 'target_node_id' => $e['target_node_id'],
                    'condition_value' => $e['condition_value'] ?? null, 'sort_order' => $i,
                ], $graph['edges'] ?? [], array_keys($graph['edges'] ?? []))),
            ], $owner->id);
            BotFlow::whereKey($saved['id'])->update(['is_active' => $active]);
        }
    }

    private function deals(PipelineService $pipelines, User $owner): void
    {
        $pipelines->ensureDefault();
        $pipeline = Pipeline::where('is_default', true)->firstOrFail();
        $stages = PipelineStage::where('pipeline_id', $pipeline->id)->orderBy('position')->get()->values();
        $rows = [
            // title, contact, stage index, value, owner, priority, days since last move
            ['Café table runners (30 pcs)', 'kabir', 0, 54000, 'arjun', 'high', 1],
            ['Hotel cushion sets (40 pcs)', 'vikram', 1, 118000, 'arjun', 'high', 2],
            ['Living room makeover', 'meera', 1, 26500, 'sara', 'medium', 4],
            ['12-room refresh', 'manav', 3, 342000, 'arjun', 'high', 1],
            ['Studio styling props', 'kavya', 2, 38500, 'sara', 'low', 6],
            ['Home office bundle', 'aditya', 2, 21900, 'arjun', 'medium', 3],
            ['Festive gifting (25 hampers)', 'tara', 0, 47500, 'sara', 'medium', 0],
            ['Restaurant planters', 'kabir', 4, 64000, 'arjun', 'medium', 8],
            ['Bulk rugs', 'aditya', 5, 89000, 'arjun', 'low', 12],
        ];
        foreach ($rows as $i => [$title, $contact, $stageIndex, $value, $dealOwner, $priority, $days]) {
            $stage = $stages[$stageIndex];
            $status = $stage->type === 'won' ? 'won' : ($stage->type === 'lost' ? 'lost' : 'open');
            Deal::create([
                'pipeline_id' => $pipeline->id, 'stage_id' => $stage->id, 'contact_id' => $this->contacts[$contact]->id,
                'owner_id' => $this->people[$dealOwner]->id, 'created_by' => $owner->id, 'title' => $title, 'value' => $value,
                'priority' => $priority, 'status' => $status, 'position' => $i + 1,
                'expected_close_date' => $this->now->addDays(10 + 3 * $i)->toDateString(),
                'stage_changed_at' => $this->now->subDays($days), 'last_activity_at' => $this->now->subDays($days),
                'closed_at' => $status === 'open' ? null : $this->now->subDays($days),
                'created_at' => $this->now->subDays($days + 6), 'updated_at' => $this->now->subDays($days),
            ]);
        }
    }

    private function commerce(User $owner): void
    {
        $products = [];
        foreach ([
            ['LL-CUSH-SAGE', 'Linen cushion covers, sage (set of 2)', 1290, null, 48],
            ['LL-THROW-SAND', 'Cotton throw, sand', 1850, 1590, 22],
            ['LL-VASE-CER', 'Ceramic vase, speckled white', 990, null, 35],
            ['LL-RUG-JUTE', 'Hand-woven jute rug, 4×6 ft', 4200, 3780, 9],
            ['LL-PLANT-TC', 'Terracotta planter, medium', 690, null, 64],
            ['LL-RUNNER-IND', 'Table runner, indigo block print', 1150, null, 30],
        ] as [$sku, $name, $price, $sale, $stock]) {
            $products[$sku] = Product::create([
                'created_by' => $owner->id, 'name' => $name, 'sku' => $sku, 'retailer_id' => $sku, 'price' => $price, 'sale_price' => $sale,
                'currency' => 'INR', 'stock' => $stock, 'availability' => 'in stock', 'is_active' => true, 'source' => 'manual',
                'description' => 'Made in small batches by artisan partners.',
            ]);
        }

        $orders = [
            // contact, items [sku, qty], status, payment, method, hours ago
            ['priya', [['LL-CUSH-SAGE', 2]], 'processing', 'paid', 'online', 3],
            ['dev', [['LL-THROW-SAND', 1], ['LL-RUNNER-IND', 1]], 'completed', 'paid', 'online', 30],
            ['neha', [['LL-VASE-CER', 2]], 'completed', 'paid', 'online', 52],
            ['isha', [['LL-PLANT-TC', 3]], 'pending', 'unpaid', 'cod', 6],
            ['riya', [['LL-RUG-JUTE', 1]], 'processing', 'paid', 'online', 20],
            ['omar', [['LL-RUNNER-IND', 2]], 'cancelled', 'unpaid', 'online', 80],
            ['zoya', [['LL-CUSH-SAGE', 1], ['LL-PLANT-TC', 1]], 'completed', 'paid', 'online', 120],
            ['karan', [['LL-THROW-SAND', 2]], 'pending', 'unpaid', 'online', 1],
        ];
        foreach ($orders as [$key, $items, $status, $payment, $method, $hoursAgo]) {
            $contact = $this->contacts[$key];
            $at = $this->now->subHours($hoursAgo);
            $total = 0;
            foreach ($items as [$sku, $qty]) {
                $total += ($products[$sku]->sale_price ?? $products[$sku]->price) * $qty;
            }
            $order = Order::create([
                'contact_id' => $contact->id, 'contact_name' => $contact->name, 'contact_phone' => '+'.$contact->wa_id,
                'total_amount' => $total, 'currency' => 'INR', 'status' => $status, 'payment_status' => $payment, 'payment_method' => $method,
                'payment_provider' => $payment === 'paid' ? 'razorpay' : null, 'paid_at' => $payment === 'paid' ? $at->addMinutes(3) : null,
                'source' => 'catalog', 'shipping_amount' => 0, 'ordered_at' => $at, 'created_at' => $at, 'updated_at' => $at,
            ]);
            foreach ($items as [$sku, $qty]) {
                OrderItem::create([
                    'order_id' => $order->id, 'retailer_id' => $sku, 'name' => $products[$sku]->name, 'quantity' => $qty,
                    'price' => $products[$sku]->sale_price ?? $products[$sku]->price, 'currency' => 'INR',
                ]);
            }
        }
    }

    private function bookings(User $owner): void
    {
        $hours = collect(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'])
            ->map(fn ($day) => ['day' => $day, 'enabled' => $day !== 'sunday', 'start' => '10:00', 'end' => '18:00'])->all();
        $staff = [];
        foreach ([['Arjun Mehta', 'Sales consultant', 'green', 'arjun'], ['Sara Khan', 'Styling expert', 'purple', 'sara']] as [$name, $designation, $color, $key]) {
            $staff[$key] = StaffMember::create([
                'user_id' => $this->people[$key]->id, 'name' => $name, 'designation' => $designation, 'email' => $this->people[$key]->email,
                'color' => $color, 'is_active' => true, 'timezone' => 'Asia/Kolkata', 'working_hours' => $hours,
            ]);
        }
        foreach ([
            ['kabir', 'arjun', 1, 11, 'scheduled', 'Bulk table runners for the second café'],
            ['meera', 'sara', 1, 15, 'scheduled', 'Living room colour consultation'],
            ['manav', 'arjun', 2, 12, 'scheduled', 'Proposal walkthrough, 12 rooms'],
            ['kavya', 'sara', 3, 16, 'scheduled', 'Props for a product shoot'],
            ['vikram', 'arjun', -1, 14, 'completed', 'Hotel project samples review'],
            ['tara', 'sara', -2, 11, 'no_show', 'Festive gifting options'],
        ] as [$key, $who, $days, $hour, $status, $notes]) {
            $start = $this->now->setTimezone('Asia/Kolkata')->addDays($days)->setTime($hour, 0)->utc();
            Appointment::create([
                'contact_id' => $this->contacts[$key]->id, 'staff_member_id' => $staff[$who]->id, 'created_by' => $owner->id,
                'starts_at' => $start, 'ends_at' => $start->addMinutes(30), 'busy_until' => $start->addMinutes(40),
                'timezone' => 'Asia/Kolkata', 'status' => $status, 'source' => 'manual', 'notes' => $notes,
            ]);
        }
    }
}
