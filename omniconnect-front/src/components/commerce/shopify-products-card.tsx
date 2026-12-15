"use client"

import { useEffect, useRef } from "react"
import Link from "next/link"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import { Package, RefreshCw } from "lucide-react"
import { toast } from "sonner"
import { shopifyApi } from "@/api/commerce.api"
import { Button, buttonClass } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Skeleton } from "@/components/ui/skeleton"
import { ErrorState } from "@/components/shared/states"
import { useMutate } from "@/hooks/use-mutate"
import { errorMessage } from "@/lib/http"
import { T, translate, useT } from "@/lib/i18n"
import { formatNumber, timeAgo } from "@/lib/utils"

/** Copies the store's products into the catalog. */
export function ShopifyProductsCard() {
  const t = useT()
  const qc = useQueryClient()
  const q = useQuery({ queryKey: ["shopify", "products"], queryFn: shopifyApi.products, refetchInterval: (s) => (s.state.data?.syncing ? 3000 : false) })
  const copy = useMutate(() => shopifyApi.copyProducts(), { invalidate: [["shopify", "products"]] })
  const d = q.data
  const was = useRef(false)
  useEffect(() => {
    if (was.current && !d?.syncing) qc.invalidateQueries({ queryKey: ["products"] })
    was.current = !!d?.syncing
  }, [d?.syncing, qc])
  return (
    <Card>
      <CardHeader title="Products" description="Copies your Shopify products into the catalog, so you can send them in chats. Copied again every night. Change them in Shopify." />
      <CardBody>
        {q.isLoading ? (
          <Skeleton className="h-12" />
        ) : q.error || !d ? (
          <ErrorState error={q.error} onRetry={() => q.refetch()} />
        ) : (
          <div className="flex flex-col gap-3 sm:flex-row sm:items-center">
            <div className="flex-1 text-sm">
              <p className="font-medium">{t("{count} products copied", { count: formatNumber(d.products_count) })}</p>
              <p className={d.error && !d.syncing ? "text-danger" : "text-muted"}>
                {d.needs_permission
                  ? t("Shopify has to allow this once. Reconnect the store and approve the new permission.")
                  : d.syncing
                    ? t("Copying now…")
                    : d.error
                      ? t(d.error)
                      : d.last_synced_at
                        ? t("Updated {time}", { time: timeAgo(d.last_synced_at) })
                        : t("Not copied yet.")}
              </p>
            </div>
            <div className="flex flex-wrap gap-2">
              {d.products_count > 0 && (
                <Link href="/commerce/catalog" className={buttonClass("ghost", "sm")}>
                  <Package /> <T>Open catalog</T>
                </Link>
              )}
              {d.needs_permission ? (
                <Button
                  size="sm"
                  onClick={async () => {
                    try {
                      window.location.assign((await shopifyApi.reconnect()).url)
                    } catch (e) {
                      toast.error(translate(errorMessage(e)))
                    }
                  }}
                >
                  <RefreshCw /> Reconnect store
                </Button>
              ) : (
                <Button size="sm" variant="outline" loading={copy.isPending || d.syncing} onClick={() => copy.mutate(undefined)}>
                  <RefreshCw /> Copy products now
                </Button>
              )}
            </div>
          </div>
        )}
      </CardBody>
    </Card>
  )
}
