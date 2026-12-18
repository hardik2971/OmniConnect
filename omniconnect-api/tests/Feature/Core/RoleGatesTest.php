<?php

namespace Tests\Feature\Core;

use App\Models\BusinessUser;
use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The API enforces the same role → module split as the platform (omniconnect-front/src/lib/rbac.ts):
 * a member without the role gets 403 from the role gate; one with the role, and an administrator, get past it.
 */
class RoleGatesTest extends CoreTestCase
{
    private const ROLE_DENIED = 'You do not have permission to perform this action.';

    private const ID = '00000000-0000-4000-8000-000000000001';

    /** @return array<string, array{string, string, string, string}> method, path, a role that may, a role that may not */
    public static function gatedRoutes(): array
    {
        $id = self::ID;
        $routes = [
            // Chatbots, chatbot settings and rules (Automation).
            ['GET', 'bot/flows', 'automation_manager', 'dashboard_viewer'],
            ['POST', 'bot/flows', 'automation_manager', 'billing_manager'],
            ['POST', 'bot/flows/import', 'automation_manager', 'operator'],
            ['POST', 'bot/webhook/test', 'automation_manager', 'operator'],
            ['GET', 'bot/chatbot-settings', 'automation_manager', 'operator'],
            ['PUT', 'bot/chatbot-settings', 'automation_manager', 'dashboard_viewer'],
            ['GET', "bot/flows/$id", 'automation_manager', 'dashboard_viewer'],
            ['PUT', "bot/flows/$id/save", 'automation_manager', 'dashboard_viewer'],
            ['POST', "bot/flows/$id/publish", 'automation_manager', 'billing_manager'],
            ['POST', "bot/flows/$id/trigger-conversation", 'automation_manager', 'operator'],
            ['PATCH', "bot/flows/$id", 'automation_manager', 'contact_manager'],
            ['DELETE', "bot/flows/$id", 'automation_manager', 'billing_manager'],
            ['GET', 'rules', 'automation_manager', 'dashboard_viewer'],
            ['POST', 'rules', 'automation_manager', 'billing_manager'],
            ['PATCH', "rules/$id", 'automation_manager', 'operator'],
            ['PATCH', "rules/$id/toggle", 'automation_manager', 'operator'],
            ['POST', "rules/$id/duplicate", 'automation_manager', 'operator'],
            ['DELETE', "rules/$id", 'automation_manager', 'dashboard_viewer'],
            // AI helpers, by the page that uses them.
            ['POST', 'ai/campaign-copy', 'template_manager', 'dashboard_viewer'],
            ['POST', 'ai/compliance-check', 'broadcast_manager', 'operator'],
            ['POST', 'ai/generate-image', 'template_manager', 'operator'],
            ['POST', 'ai/generate-flow', 'automation_manager', 'operator'],
            ['POST', 'ai/edit-flow', 'automation_manager', 'operator'],
            ['GET', 'ai/agent/knowledge', 'automation_manager', 'billing_manager'],
            ['PUT', 'ai/agent/knowledge', 'automation_manager', 'operator'],
            ['DELETE', 'ai/agent/knowledge', 'automation_manager', 'operator'],
            ['POST', 'ai/agent/ask', 'automation_manager', 'dashboard_viewer'],
            ['POST', 'ai/agent/trigger-conversation', 'operator', 'dashboard_viewer'],
            ['POST', 'ai/agent/suggest-reply', 'operator', 'dashboard_viewer'],
            ['POST', 'ai/agent/rewrite', 'operator', 'billing_manager'],
            // Account summary e-mails (report data).
            ['GET', 'account-report-schedules', 'dashboard_viewer', 'billing_manager'],
            ['POST', 'account-report-schedules', 'dashboard_viewer', 'operator'],
            ['PATCH', "account-report-schedules/$id", 'dashboard_viewer', 'operator'],
            ['DELETE', "account-report-schedules/$id", 'dashboard_viewer', 'operator'],
            // Commerce.
            ['PUT', 'checkout/settings', 'automation_manager', 'operator'],
            ['POST', 'checkout/address-flow/provision', 'automation_manager', 'operator'],
            ['GET', 'order-automations/settings', 'automation_manager', 'operator'],
            ['PUT', 'order-automations/settings', 'automation_manager', 'operator'],
            ['POST', 'order-automations/templates/provision', 'automation_manager', 'operator'],
            ['PUT', 'order-automations/automation-templates', 'automation_manager', 'operator'],
            ['GET', 'orders', 'automation_manager', 'operator'],
            ['POST', 'orders', 'automation_manager', 'operator'],
            ['POST', 'orders/export', 'automation_manager', 'dashboard_viewer'],
            ['GET', 'orders/all', 'automation_manager', 'operator'],
            ['GET', "orders/$id", 'automation_manager', 'operator'],
            ['PATCH', "orders/$id/status", 'automation_manager', 'operator'],
            ['POST', "orders/$id/payment-request", 'automation_manager', 'operator'],
            ['POST', "orders/$id/refund", 'automation_manager', 'operator'],
            ['POST', "orders/$id/cod-collected", 'automation_manager', 'operator'],
            ['POST', 'products', 'automation_manager', 'operator'],
            ['POST', 'products/catalog-sync', 'automation_manager', 'operator'],
            ['PATCH', "products/$id", 'automation_manager', 'operator'],
            ['DELETE', "products/$id", 'automation_manager', 'operator'],
            ['GET', 'payments/razorpay/summary', 'automation_manager', 'operator'],
            ['GET', 'payments/razorpay/requests', 'automation_manager', 'dashboard_viewer'],
            ['POST', 'payments/razorpay/requests', 'automation_manager', 'operator'],
            ['POST', 'payments/razorpay/transactions/pay_123/refund', 'automation_manager', 'operator'],
            ['GET', 'payments/creem/transactions', 'automation_manager', 'billing_manager'],
            ['POST', "payments/creem/requests/$id/send", 'automation_manager', 'operator'],
            ['GET', 'connectors/razorpay/setup', 'automation_manager', 'developer'],
            ['POST', 'connectors/razorpay/connect', 'automation_manager', 'developer'],
            ['POST', 'connectors/razorpay/disconnect', 'automation_manager', 'operator'],
            ['POST', 'connectors/creem/connect', 'automation_manager', 'developer'],
            ['POST', 'connectors/creem/recheck', 'automation_manager', 'operator'],
            ['GET', 'connectors/shopify/orders', 'automation_manager', 'operator'],
            ['GET', "connectors/shopify/orders/$id", 'automation_manager', 'operator'],
            ['GET', 'connectors/shopify/abandoned-checkouts', 'dashboard_viewer', 'operator'],
            ['GET', 'connectors/shopify/stats', 'automation_manager', 'operator'],
            ['GET', 'connectors/woocommerce/orders', 'automation_manager', 'operator'],
            // Outgoing webhooks: the list holds signing secrets, the log holds payloads.
            ['GET', 'connectors/webhooks', 'developer', 'operator'],
            ['GET', 'connectors/webhooks/logs', 'developer', 'automation_manager'],
            ['GET', 'connectors/webhooks/events', 'developer', 'operator'],
            // Campaign recipients (phone numbers).
            ['GET', 'campaigns/export', 'broadcast_manager', 'operator'],
            ['GET', "campaigns/$id/recipients", 'broadcast_manager', 'dashboard_viewer'],
            // Invoice address and Meta charges.
            ['GET', 'billing/details', 'billing_manager', 'operator'],
            ['GET', 'billing/charges', 'billing_manager', 'dashboard_viewer'],
            ['PUT', 'billing/details', 'billing_manager', 'operator'],
            // Commerce → Discounts is an automation manager page; agents and broadcasts still make codes.
            ['POST', 'discount-codes', 'automation_manager', 'dashboard_viewer'],
            ['PATCH', "discount-codes/$id", 'automation_manager', 'contact_manager'],
            ['DELETE', "discount-codes/$id", 'automation_manager', 'developer'],
            ['POST', 'discount-codes', 'operator', 'template_manager'],
            ['POST', 'discount-codes', 'broadcast_manager', 'billing_manager'],
            // Pickers on other pages: the chatbot "create deal" step and the email template test send.
            ['GET', 'pipelines', 'automation_manager', 'dashboard_viewer'],
            ['GET', 'pipelines', 'operator', 'template_manager'],
            ['GET', "pipelines/$id/board", 'contact_manager', 'automation_manager'],
            ['POST', 'pipelines', 'contact_manager', 'automation_manager'],
            ['GET', 'email-templates/mailboxes', 'template_manager', 'operator'],
            ['GET', 'email-templates/mailboxes', 'broadcast_manager', 'automation_manager'],
            // Store and workspace settings stay administrator-only (the pages hide these controls from others).
            ['PUT', 'connectors/shopify/settings', 'administrator', 'automation_manager'],
            ['POST', 'connectors/shopify/templates/provision', 'administrator', 'automation_manager'],
            ['POST', 'connectors/shopify/products/sync', 'administrator', 'automation_manager'],
            ['POST', 'connectors/shopify/addon', 'administrator', 'automation_manager'],
            ['POST', 'connectors/woocommerce/sync', 'administrator', 'automation_manager'],
            ['PUT', 'connectors/woocommerce/settings', 'administrator', 'automation_manager'],
            ['POST', 'settings/whatsapp-business-account/catalog/connect', 'administrator', 'automation_manager'],
            ['DELETE', 'settings/whatsapp-business-account/catalog', 'administrator', 'automation_manager'],
            ['PATCH', 'calling/settings', 'administrator', 'operator'],
            ['POST', '2fa/setup-totp', 'administrator', 'operator'],
            ['GET', 'connected-accounts', 'administrator', 'automation_manager'],
        ];
        $cases = [];
        foreach ($routes as $r) {
            $key = "{$r[0]} {$r[1]}";
            $cases[isset($cases[$key]) ? "$key ({$r[2]})" : $key] = $r; // one route may be checked for several roles
        }

        return $cases;
    }

    #[DataProvider('gatedRoutes')]
    public function test_the_role_gate(string $method, string $path, string $allowed, string $denied): void
    {
        $this->createTenant();

        $no = $this->as($this->member([$denied]))->json($method, "/api/v1/$path");
        $no->assertStatus(403)->assertJsonPath('message', self::ROLE_DENIED);

        foreach ([[$allowed], ['administrator']] as $roles) {
            $res = $this->as($this->member($roles))->json($method, "/api/v1/$path");
            $json = str_contains((string) $res->headers->get('Content-Type'), 'json'); // exports answer a file
            $this->assertNotSame(self::ROLE_DENIED, $json ? $res->json('message') : null, implode(',', $roles)." was stopped by the role gate on $method $path");
            $this->assertLessThan(500, $res->status(), implode(',', $roles)." got {$res->status()} on $method $path: ".$res->getContent());
        }
    }

    /** Reads other screens need stay open: the inbox's product picker and store currency, the integrations status. */
    public function test_shared_reads_stay_open(): void
    {
        $this->createTenant();
        $operator = $this->member(['operator']);
        $this->as($operator)->getJson('/api/v1/products')->assertOk();
        $this->as($operator)->getJson('/api/v1/checkout/settings')->assertOk();
        $this->as($this->member(['developer']))->getJson('/api/v1/connectors/razorpay/status')->assertOk();
        $this->as($this->member(['contact_manager']))->getJson('/api/v1/campaigns')->assertOk();
    }

    /** A second person in the same workspace with the given roles. */
    private function member(array $roles): string
    {
        $user = User::create(['name' => 'Member', 'email' => uniqid('m').'@example.com', 'password' => 'Password123', 'is_email_verified' => true]);
        BusinessUser::create(['business_id' => $this->business->id, 'user_id' => $user->id, 'roles' => $roles, 'accepted_at' => now()]);
        $t = $user->createToken('t');
        $t->accessToken->forceFill(['business_id' => $this->business->id])->save();

        return $t->plainTextToken;
    }

    private function as(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json']);
    }
}
