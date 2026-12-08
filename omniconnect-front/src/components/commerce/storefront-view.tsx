"use client"

import { useQuery } from "@tanstack/react-query"
import { Sparkles, XCircle } from "lucide-react"
import { toast } from "sonner"
import { StatusBadge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Skeleton } from "@/components/ui/skeleton"
import { PageHeader } from "@/components/shared/page-header"
import { SettingsFormCard } from "@/components/shared/settings-form"
import { ErrorState } from "@/components/shared/states"
import { confirm } from "@/components/shared/confirm"
import { CommerceNav } from "@/components/commerce/commerce-nav"
import { AutomationTemplatesCard, TemplatesProvisionCard } from "@/components/commerce/automation-cards"
import { ShopifyConnectionCard, useShopifyStatus } from "@/components/commerce/shopify-shared"
import { shopifyApi } from "@/api/commerce.api"
import { useMutate } from "@/hooks/use-mutate"
import { formatCurrency, formatDate } from "@/lib/utils"

const SHOPIFY_EVENTS = ["order_created", "order_paid", "order_fulfilled", "order_cancelled", "abandoned_checkout", "cod_confirmation"]

function AddonCard() {
  const q = useQuery({ queryKey: ["shopify", "addon"], queryFn: shopifyApi.addon })
  const buy = useMutate(() => shopifyApi.buyAddon({}), {
    onSuccess: (d) => {
      if (d.confirmation_url) window.location.assign(d.confirmation_url)
      else toast.success("Add-on activated")
    },
    invalidate: [["shopify", "addon"]],
  })
  const cancel = useMutate(() => shopifyApi.cancelAddon(), { success: "Add-on cancelled", invalidate: [["shopify", "addon"]] })
  const d = q.data ?? {}
  const active = d.active === true || d.status === "active"
  return (
    <Card>
      <CardHeader
        title="Shopify add-on"
        description="Billed through Shopify. Unlocks cart recovery and order updates for your store."
        action={q.data ? <StatusBadge status={active ? "active" : String(d.status ?? "inactive")} /> : undefined}
      />
      <CardBody>
        {q.isLoading ? (
          <Skeleton className="h-12" />
        ) : q.error ? (
          <ErrorState error={q.error} onRetry={() => q.refetch()} />
        ) : (
          <div className="flex flex-col gap-3 sm:flex-row sm:items-center">
            <div className="flex-1 text-sm">
              <p className="font-medium">{String(d.name ?? "WhatsApp commerce add-on")}</p>
              <p className="text-muted">
                {typeof d.price === "number" ? `${formatCurrency(d.price, String(d.currency ?? "USD"))} a month` : "Pricing shown in Shopify at approval"}
                {typeof d.current_period_end === "string" && active ? `, renews ${formatDate(d.current_period_end)}` : ""}
              </p>
            </div>
            {active ? (
              <Button
                variant="outline"
                size="sm"
                loading={cancel.isPending}
                onClick={async () => {
                  if (await confirm({ title: "Cancel the Shopify add-on?", description: "Automations stop at the end of the billing period.", danger: true, confirmLabel: "Cancel add-on" }))
                    cancel.mutate()
                }}
              >
                <XCircle /> Cancel add-on
              </Button>
            ) : (
              <Button size="sm" loading={buy.isPending} onClick={() => buy.mutate()}>
                <Sparkles /> Activate add-on
              </Button>
            )}
          </div>
        )}
      </CardBody>
    </Card>
  )
}

export function StorefrontView() {
  const status = useShopifyStatus()
  return (
    <>
      <PageHeader title="Storefront" description="How your Shopify store talks to customers on WhatsApp." />
      <CommerceNav />
      <ShopifyConnectionCard />
      {status.data?.connected && (
        <div className="grid gap-6 xl:grid-cols-2">
          <SettingsFormCard
            title="Store automations"
            queryKey={["shopify", "settings"]}
            load={shopifyApi.settings}
            save={shopifyApi.updateSettings}
            fields={[
              { name: "order_notifications_enabled", label: "Send order updates", type: "switch" },
              { name: "abandoned_cart_enabled", label: "Recover abandoned carts", type: "switch" },
              { name: "abandoned_cart_delay_minutes", label: "First reminder after (minutes)", type: "number", min: 5 },
              { name: "cod_confirmation_enabled", label: "Confirm COD orders", type: "switch" },
              { name: "opt_in_required", label: "Only message shoppers who opted in", type: "switch", full: true },
            ]}
          />
          <div className="space-y-6">
            <AddonCard />
            <TemplatesProvisionCard queryKey={["shopify", "templates"]} load={shopifyApi.templates} provision={shopifyApi.provisionTemplates} />
          </div>
          <div className="xl:col-span-2">
            <AutomationTemplatesCard
              description="Choose the template sent for each store event."
              queryKey={["shopify", "automation-templates"]}
              load={shopifyApi.automationTemplates}
              save={shopifyApi.updateAutomationTemplates}
              events={SHOPIFY_EVENTS}
            />
          </div>
        </div>
      )}
    </>
  )
}
