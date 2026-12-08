"use client"

import { PageHeader } from "@/components/shared/page-header"
import { SettingsFormCard } from "@/components/shared/settings-form"
import { CommerceNav } from "@/components/commerce/commerce-nav"
import { AutomationTemplatesCard, TemplatesProvisionCard } from "@/components/commerce/automation-cards"
import { orderAutomationsApi } from "@/api/commerce.api"

export const ORDER_EVENTS = ["order_received", "order_confirmed", "payment_reminder", "payment_received", "order_shipped", "order_delivered", "order_cancelled"]

export function OrderAutomationsView() {
  return (
    <>
      <PageHeader title="Order automations" description="Keep customers updated from cart to doorstep without typing a message." />
      <CommerceNav />
      <div className="grid gap-6 xl:grid-cols-2">
        <SettingsFormCard
          title="Order updates"
          description="Turn automatic order messages on or off."
          queryKey={["order-automations", "settings"]}
          load={orderAutomationsApi.settings}
          save={orderAutomationsApi.updateSettings}
          fields={[
            { name: "enabled", label: "Send automatic order updates", type: "switch", full: true },
            { name: "auto_confirm_orders", label: "Confirm new orders automatically", type: "switch" },
            { name: "cod_enabled", label: "Allow cash on delivery", type: "switch" },
            { name: "payment_reminder_enabled", label: "Remind unpaid customers", type: "switch" },
            { name: "payment_reminder_delay_hours", label: "Reminder after (hours)", type: "number", min: 1 },
            { name: "notify_team_on_order", label: "Notify my team about new orders", type: "switch" },
          ]}
        />
        <TemplatesProvisionCard
          queryKey={["order-automations", "templates"]}
          load={orderAutomationsApi.templates}
          provision={orderAutomationsApi.provisionTemplates}
        />
        <div className="xl:col-span-2">
          <AutomationTemplatesCard
            queryKey={["order-automations", "automation-templates"]}
            load={orderAutomationsApi.automationTemplates}
            save={orderAutomationsApi.updateAutomationTemplates}
            events={ORDER_EVENTS}
          />
        </div>
      </div>
    </>
  )
}
