"use client"

import { PageHeader } from "@/components/shared/page-header"
import { CommerceNav } from "@/components/commerce/commerce-nav"
import { AutomationTemplatesCard, TemplatesProvisionCard, type AutomationEvent } from "@/components/commerce/automation-cards"
import { orderAutomationsApi } from "@/api/commerce.api"

const BASE_VARS = ["customer_name", "order_number", "order_total", "currency"]

/** The catalog-order events the API sends (`CommerceConstants::EVENTS`), with the status change that triggers each. */
export const ORDER_EVENTS: AutomationEvent[] = [
  { key: "order_placed", label: "Order received", hint: "When a customer places an order from your WhatsApp catalog.", settingKey: "order_placed_enabled", vars: BASE_VARS },
  { key: "payment_link", label: "Payment request", hint: "When you send a payment link for an order.", settingKey: "payment_link_enabled", vars: [...BASE_VARS, "payment_url"] },
  { key: "payment_received", label: "Payment received", hint: "When the order is paid online or marked as cash collected.", settingKey: "payment_received_enabled", vars: [...BASE_VARS, "payment_url"] },
  { key: "order_processing", label: "Order processing", hint: "When you change the order status to Processing.", settingKey: "order_processing_enabled", vars: BASE_VARS },
  { key: "order_completed", label: "Order completed", hint: "When you change the order status to Completed.", settingKey: "order_completed_enabled", vars: BASE_VARS },
  { key: "order_cancelled", label: "Order cancelled", hint: "When you change the order status to Cancelled.", settingKey: "order_cancelled_enabled", vars: BASE_VARS },
  { key: "refund", label: "Refund processed", hint: "When you refund a paid order.", settingKey: "refund_enabled", vars: [...BASE_VARS, "payment_url"] },
]

export function OrderAutomationsView() {
  return (
    <>
      <PageHeader title="Order automations" description="Keep customers updated from cart to doorstep without typing a message." />
      <CommerceNav />
      <div className="grid grid-cols-1 gap-6 xl:grid-cols-[minmax(0,1.6fr)_minmax(0,1fr)]">
        <AutomationTemplatesCard
          description="Each message goes out automatically when its step happens. Use the built-in template or pick one of your own."
          events={ORDER_EVENTS}
          settings={{ queryKey: ["order-automations", "settings"], load: orderAutomationsApi.settings, save: orderAutomationsApi.updateSettings }}
          templates={{
            queryKey: ["order-automations", "automation-templates"],
            load: orderAutomationsApi.automationTemplates,
            save: orderAutomationsApi.updateAutomationTemplates,
          }}
        />
        <TemplatesProvisionCard
          title="Built-in templates"
          queryKey={["order-automations", "templates"]}
          load={orderAutomationsApi.templates}
          provision={orderAutomationsApi.provisionTemplates}
        />
      </div>
    </>
  )
}
