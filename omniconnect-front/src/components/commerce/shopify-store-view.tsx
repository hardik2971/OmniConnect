"use client"

import { useEffect, useRef } from "react"
import { useRouter, useSearchParams } from "next/navigation"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import { toast } from "sonner"
import { Lock, Sparkles, XCircle } from "lucide-react"
import { StatusBadge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Skeleton } from "@/components/ui/skeleton"
import { PageHeader } from "@/components/shared/page-header"
import { ErrorState } from "@/components/shared/states"
import { confirm } from "@/components/shared/confirm"
import { ShopifyProductsCard } from "@/components/commerce/shopify-products-card"
import { CommerceNav } from "@/components/commerce/commerce-nav"
import { AutomationTemplatesCard, TemplatesProvisionCard, type AutomationEvent } from "@/components/commerce/automation-cards"
import { ShopifyConnectionCard, useCanManageStore, useShopifyStatus } from "@/components/commerce/shopify-shared"
import { shopifyApi } from "@/api/commerce.api"
import { useMutate } from "@/hooks/use-mutate"
import { errorMessage } from "@/lib/http"
import { formatCurrency, formatDate } from "@/lib/utils"
import { T, translate, useT } from "@/lib/i18n"

/** Shopify store events (`ShopifyConfig::automationEvents()`). */
export const SHOPIFY_EVENTS: AutomationEvent[] = [
  { key: "order_confirmation", label: "Order confirmation", hint: "When a new order is placed in your store.", settingKey: "order_confirmation_enabled", vars: ["customer_name", "order_number", "order_total", "currency", "order_status_url"] },
  { key: "cod", label: "Cash on delivery confirmation", hint: "Asks COD customers to confirm or cancel their order.", settingKey: "cod_enabled", vars: ["customer_name", "order_number", "order_total", "currency"] },
  { key: "payment_pending", label: "Payment pending", hint: "When an order is waiting for payment.", settingKey: "payment_pending_enabled", vars: ["customer_name", "order_number", "order_total", "currency", "payment_url", "order_status_url"] },
  { key: "payment_received", label: "Payment received", hint: "When an order is marked as paid.", settingKey: "payment_received_enabled", vars: ["customer_name", "order_number", "order_total", "currency", "order_status_url"] },
  { key: "order_on_hold", label: "Order on hold", hint: "When fulfilment of an order is put on hold.", settingKey: "order_on_hold_enabled", vars: ["customer_name", "order_number", "order_status_url"] },
  { key: "shipment", label: "Shipment update", hint: "When an order ships, with its tracking link.", settingKey: "shipment_enabled", vars: ["customer_name", "order_number", "tracking_number", "tracking_url", "order_status_url"] },
  { key: "order_delivered", label: "Order delivered", hint: "When the carrier marks the order delivered.", settingKey: "order_delivered_enabled", vars: ["customer_name", "order_number", "order_status_url"] },
  { key: "abandoned_cart", label: "Abandoned cart reminder", hint: "When a shopper leaves checkout without paying.", settingKey: "abandoned_cart_enabled", vars: ["customer_name", "recovery_url", "order_total", "currency"] },
]

export function useShopifyAddon(enabled: boolean) {
  return useQuery({ queryKey: ["shopify", "addon"], queryFn: shopifyApi.addon, enabled })
}

function AddonCard({ canManage }: { canManage: boolean }) {
  const t = useT()
  const q = useShopifyAddon(true)
  const buy = useMutate(() => shopifyApi.buyAddon(), {
    onSuccess: (d) => {
      if (d?.confirmation_url) window.location.assign(d.confirmation_url)
    },
    invalidate: [["shopify", "addon"]],
  })
  const cancel = useMutate(() => shopifyApi.cancelAddon(), { success: "Shopify automations cancelled", invalidate: [["shopify"]] })
  const d = q.data
  const active = !!d?.automations_active
  const pendingUrl = d?.addon?.status === "pending" ? d.addon.confirmation_url : null
  const viaPlan = active && d?.source && d.source !== "addon"
  return (
    <Card>
      <CardHeader
        title="Shopify automations"
        description="Order updates, COD confirmation and cart recovery for your store, billed through Shopify."
        action={d ? <StatusBadge status={active ? "active" : (d.addon?.status ?? "inactive")} /> : undefined}
      />
      <CardBody>
        {q.isLoading ? (
          <Skeleton className="h-12" />
        ) : q.error ? (
          <ErrorState error={q.error} onRetry={() => q.refetch()} />
        ) : (
          <div className="flex flex-col gap-3 sm:flex-row sm:items-center">
            <div className="flex-1 text-sm">
              <p className="font-medium">
                {viaPlan
                  ? t("Included in your plan")
                  : typeof d?.price === "number"
                    ? t("{price} a month", { price: formatCurrency(d.price, d.currency || "USD") })
                    : t("Monthly add-on")}
              </p>
              <p className="text-muted">
                {active
                  ? d?.addon?.current_period_end
                    ? t("Renews {date}", { date: formatDate(d.addon.current_period_end) })
                    : t("Automations are on.")
                  : pendingUrl
                    ? t("Waiting for you to approve the charge in Shopify.")
                    : t("Turn it on to send automatic WhatsApp messages for your store.")}
              </p>
            </div>
            {!canManage ? null : active && !viaPlan ? (
              <Button
                variant="outline"
                size="sm"
                loading={cancel.isPending}
                onClick={async () => {
                  if (await confirm({ title: "Cancel Shopify automations?", description: "Automatic store messages stop right away.", danger: true, confirmLabel: "Cancel add-on" }))
                    cancel.mutate()
                }}
              >
                <XCircle /> Cancel
              </Button>
            ) : !active ? (
              pendingUrl ? (
                <Button size="sm" onClick={() => window.location.assign(pendingUrl)}>
                  <Sparkles /> Approve in Shopify
                </Button>
              ) : (
                <Button size="sm" loading={buy.isPending} onClick={() => buy.mutate()}>
                  <Sparkles /> Turn on automations
                </Button>
              )
            ) : null}
          </div>
        )}
      </CardBody>
    </Card>
  )
}

/** Shopify sends the merchant back here (?shopify_addon_id) after approving the add-on charge: confirm it once. */
function useAddonReturn() {
  const params = useSearchParams()
  const router = useRouter()
  const qc = useQueryClient()
  const addonId = params.get("shopify_addon_id")
  const ran = useRef(false)
  useEffect(() => {
    if (!addonId || ran.current) return
    ran.current = true
    shopifyApi
      .verifyAddon(addonId)
      .then(() => toast.success(translate("Shopify automations are on")))
      .catch((e) => toast.error(translate(errorMessage(e, "We couldn't confirm the Shopify charge. Try again from this page."))))
      .finally(() => {
        qc.invalidateQueries({ queryKey: ["shopify"] })
        router.replace("/commerce/shopify")
      })
  }, [addonId, qc, router])
}

export function ShopifyStoreView() {
  useAddonReturn()
  const status = useShopifyStatus()
  const connected = !!status.data?.connected
  const addon = useShopifyAddon(connected)
  const locked = connected && addon.data && !addon.data.automations_active
  const canManage = useCanManageStore()

  return (
    <>
      <PageHeader title="Shopify store" description="Connect your Shopify store and choose the WhatsApp messages it sends." />
      <CommerceNav />
      <ShopifyConnectionCard />
      {connected && (
        <div className="grid grid-cols-1 gap-6 xl:grid-cols-[minmax(0,1.6fr)_minmax(0,1fr)]">
          <AutomationTemplatesCard
            title="Store messages"
            description="Each message goes out automatically when its store event happens."
            events={SHOPIFY_EVENTS}
            settings={{ queryKey: ["shopify", "settings"], load: shopifyApi.settings, save: shopifyApi.updateSettings }}
            templates={{ queryKey: ["shopify", "automation-templates"], load: shopifyApi.automationTemplates, save: shopifyApi.updateAutomationTemplates }}
            locked={
              !canManage ? (
                <p className="mb-3 flex items-center gap-2 rounded-lg bg-surface-2 px-3 py-2 text-sm text-muted">
                  <Lock className="size-4" /> <T>Only administrators can change these messages.</T>
                </p>
              ) : locked ? (
                <p className="mb-3 flex items-center gap-2 rounded-lg bg-warning-soft px-3 py-2 text-sm text-warning">
                  <Lock className="size-4" /> <T>Turn on Shopify automations to change these messages.</T>
                </p>
              ) : undefined
            }
          />
          <div className="space-y-6">
            <AddonCard canManage={canManage} />
            <ShopifyProductsCard />
            <TemplatesProvisionCard
              title="Store templates"
              queryKey={["shopify", "templates"]}
              load={shopifyApi.templates}
              provision={shopifyApi.provisionTemplates}
              readOnly={!canManage}
            />
          </div>
        </div>
      )}
    </>
  )
}
