"use client"

import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { RefreshCw, ShoppingBag, Store, Unplug } from "lucide-react"
import { toast } from "sonner"
import { StatusBadge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Field, Input } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { ErrorState } from "@/components/shared/states"
import { confirm } from "@/components/shared/confirm"
import { shopifyApi } from "@/api/commerce.api"
import { useMutate } from "@/hooks/use-mutate"
import { errorMessage } from "@/lib/http"
import { formatDate } from "@/lib/utils"

export function useShopifyStatus() {
  return useQuery({ queryKey: ["shopify", "status"], queryFn: shopifyApi.status })
}

/** Connect (OAuth install), reconnect and disconnect a Shopify store. */
export function ShopifyConnectionCard({ compact }: { compact?: boolean }) {
  const status = useShopifyStatus()
  const [shop, setShop] = useState("")
  const [busy, setBusy] = useState(false)
  const disconnect = useMutate(() => shopifyApi.disconnect(), { success: "Shopify disconnected", invalidate: [["shopify"]] })

  const go = async (fn: () => Promise<{ url: string }>) => {
    setBusy(true)
    try {
      const { url } = await fn()
      window.location.assign(url)
    } catch (e) {
      toast.error(errorMessage(e))
      setBusy(false)
    }
  }

  return (
    <Card className="mb-6">
      {!compact && (
        <CardHeader
          title="Shopify store"
          description="Sync orders, recover abandoned carts and send order updates from your Shopify store."
          action={status.data ? <StatusBadge status={status.data.connected ? "connected" : "disconnected"} /> : undefined}
        />
      )}
      <CardBody>
        {status.isLoading ? (
          <Skeleton className="h-12" />
        ) : status.error ? (
          <ErrorState error={status.error} onRetry={() => status.refetch()} />
        ) : status.data?.connected ? (
          <div className="flex flex-col gap-3 sm:flex-row sm:items-center">
            <span className="flex size-10 items-center justify-center rounded-xl bg-success-soft text-success">
              <Store className="size-5" />
            </span>
            <div className="flex-1 text-sm">
              <p className="font-medium">{status.data.shop ?? "Shopify store"}</p>
              {status.data.connected_at && <p className="text-muted">Connected {formatDate(status.data.connected_at)}</p>}
            </div>
            <div className="flex gap-2">
              <Button variant="outline" size="sm" loading={busy} onClick={() => go(shopifyApi.reconnect)}>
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
          </div>
        ) : (
          <form
            className="flex flex-col gap-3 sm:flex-row sm:items-end"
            onSubmit={(e) => {
              e.preventDefault()
              void go(() => shopifyApi.connectUrl(shop.trim() || undefined))
            }}
          >
            <Field label="Store address" hint="You'll approve access in Shopify, then return here." className="flex-1">
              <Input value={shop} onChange={(e) => setShop(e.target.value)} placeholder="your-store.myshopify.com" />
            </Field>
            <Button type="submit" loading={busy}>
              <ShoppingBag /> Connect Shopify
            </Button>
          </form>
        )}
      </CardBody>
    </Card>
  )
}
