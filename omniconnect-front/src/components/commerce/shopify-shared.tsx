"use client"

import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { ExternalLink, RefreshCw, ShoppingBag, Store, Unplug } from "lucide-react"
import { toast } from "sonner"
import { StatusBadge } from "@/components/ui/badge"
import { Button, type ButtonVariant } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Field, Input } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { ErrorState } from "@/components/shared/states"
import { confirm } from "@/components/shared/confirm"
import { shopifyApi } from "@/api/commerce.api"
import { useMutate } from "@/hooks/use-mutate"
import { errorMessage } from "@/lib/http"
import { T, translate, useT } from "@/lib/i18n"
import { canAccess } from "@/lib/rbac"
import { useRoles } from "@/store/auth-store"
import { cn, formatDate } from "@/lib/utils"

export function useShopifyStatus() {
  return useQuery({ queryKey: ["shopify", "status"], queryFn: shopifyApi.status })
}

/** Connecting the store, its settings, messages, templates, add-on and product copy are administrator-only in the API. */
export function useCanManageStore() {
  return canAccess(useRoles(), "settings")
}

/** Sends the merchant to Shopify to approve the permissions we added since they connected. */
export async function reconnectShopify() {
  try {
    window.location.assign((await shopifyApi.reconnect()).url)
  } catch (e) {
    toast.error(translate(errorMessage(e)))
  }
}

/** The reconnect button for administrators; everyone else is told who can do it. */
export function ReconnectShopifyButton({ label = "Reconnect store", variant = "primary", className, title }: { label?: string; variant?: ButtonVariant; className?: string; title?: string }) {
  if (!useCanManageStore()) return <p className={cn("text-xs text-muted", className)}><T>Ask an administrator to reconnect the store.</T></p>
  return (
    <Button size="sm" variant={variant} className={className} title={title} onClick={reconnectShopify}>
      <RefreshCw /> {label}
    </Button>
  )
}

/** "my-store", "my-store.myshopify.com" or an admin URL → my-store.myshopify.com (the API re-validates). */
function normaliseShop(input: string): string {
  let s = input.trim().toLowerCase().replace(/^https?:\/\//, "")
  const admin = s.match(/^admin\.shopify\.com\/store\/([a-z0-9-]+)/)
  if (admin) return `${admin[1]}.myshopify.com`
  s = s.split("/")[0]
  return s && !s.includes(".") ? `${s}.myshopify.com` : s
}

/** Connect (OAuth install), reconnect and disconnect a Shopify store. */
export function ShopifyConnectionCard({ description }: { description?: string }) {
  const t = useT()
  const status = useShopifyStatus()
  const canManage = useCanManageStore()
  const [shop, setShop] = useState("")
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState<"connect" | "store" | "reconnect" | null>(null)
  const disconnect = useMutate(() => shopifyApi.disconnect(), { success: "Shopify disconnected", invalidate: [["shopify"]] })

  const go = async (which: "connect" | "store" | "reconnect", fn: () => Promise<{ url: string }>) => {
    setBusy(which)
    setError(null)
    try {
      const { url } = await fn()
      window.location.assign(url)
    } catch (e) {
      toast.error(t(errorMessage(e)))
      setBusy(null)
    }
  }
  const s = status.data

  return (
    <Card className="mb-6">
      <CardHeader
        title="Shopify store"
        description={description ?? "Sync orders, recover abandoned carts and send order updates from your Shopify store."}
        action={s ? <StatusBadge status={s.connected ? "connected" : "disconnected"} /> : undefined}
      />
      <CardBody>
        {status.isLoading ? (
          <Skeleton className="h-12" />
        ) : status.error ? (
          <ErrorState error={status.error} onRetry={() => status.refetch()} />
        ) : s?.connected ? (
          <div className="flex flex-col gap-3 sm:flex-row sm:items-center">
            <span className="flex size-10 items-center justify-center rounded-xl bg-success-soft text-success">
              <Store className="size-5" />
            </span>
            <div className="flex-1 text-sm">
              <p className="font-medium">{s.shop_name ?? s.shop_domain ?? t("Shopify store")}</p>
              <p className="text-muted">
                {s.shop_domain}
                {s.currency ? ` · ${s.currency}` : ""}
                {s.connected_at ? ` · ${t("connected {date}", { date: formatDate(s.connected_at) })}` : ""}
              </p>
            </div>
            {canManage && (
            <div className="flex gap-2">
              <Button variant="outline" size="sm" loading={busy === "reconnect"} onClick={() => go("reconnect", shopifyApi.reconnect)}>
                <RefreshCw /> Reconnect
              </Button>
              <Button
                variant="outline"
                size="sm"
                loading={disconnect.isPending}
                onClick={async () => {
                  if (await confirm({ title: "Disconnect Shopify?", description: "Order sync and cart recovery stop until you connect again.", danger: true, confirmLabel: "Disconnect" }))
                    disconnect.mutate()
                }}
              >
                <Unplug /> Disconnect
              </Button>
            </div>
            )}
          </div>
        ) : !canManage ? (
          <p className="text-sm text-muted">{t("Ask an administrator to connect your Shopify store.")}</p>
        ) : (
          <div className="space-y-4">
            <form
              className="flex flex-col gap-3 sm:flex-row sm:items-end"
              onSubmit={(e) => {
                e.preventDefault()
                const domain = normaliseShop(shop)
                if (!domain) {
                  setError("Enter your store address, or install from the Shopify App Store below.")
                  return
                }
                void go("connect", () => shopifyApi.connectUrl(domain))
              }}
            >
              <Field
                label="Store address"
                htmlFor="shopify-shop"
                error={error ?? undefined}
                hint="Your .myshopify.com address. You'll approve access in Shopify, then come back here."
                className="flex-1"
              >
                <Input id="shopify-shop" value={shop} onChange={(e) => setShop(e.target.value)} placeholder="your-store.myshopify.com" aria-invalid={!!error} />
              </Field>
              <Button type="submit" loading={busy === "connect"}>
                <ShoppingBag /> Connect store
              </Button>
            </form>
            <div className="flex flex-col gap-2 border-t border-border pt-4 text-sm sm:flex-row sm:items-center sm:justify-between">
              <p className="text-muted">{t("Don't know your store address? Install the app from Shopify and your store connects automatically.")}</p>
              <Button variant="outline" size="sm" loading={busy === "store"} onClick={() => go("store", () => shopifyApi.connectUrl())}>
                <ExternalLink /> Install from Shopify App Store
              </Button>
            </div>
          </div>
        )}
      </CardBody>
    </Card>
  )
}
