"use client"

import { useState } from "react"
import Link from "next/link"
import { useQuery } from "@tanstack/react-query"
import { ArrowRight, Send, ShoppingCart, Undo2, Wallet } from "lucide-react"
import { StatusBadge } from "@/components/ui/badge"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Progress } from "@/components/ui/progress"
import { Skeleton, SkeletonRows } from "@/components/ui/skeleton"
import { PageHeader } from "@/components/shared/page-header"
import { StatCard } from "@/components/shared/stat-card"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { AnalyticsNav, RangeSelect, rangeParams, type AnalyticsRange } from "@/components/analytics/analytics-shared"
import { ShopifyConnectionCard, useShopifyStatus } from "@/components/commerce/shopify-shared"
import { shopifyApi } from "@/api/commerce.api"
import { formatCurrency, formatNumber, formatPercent, timeAgo } from "@/lib/utils"
import { T, useT } from "@/lib/i18n"

function Step({ label, value, of }: { label: string; value: number; of: number }) {
  const share = of ? (value / of) * 100 : 0
  return (
    <li>
      <div className="mb-1.5 flex items-baseline justify-between gap-3 text-sm">
        <span><T>{label}</T></span>
        <span className="tabular-nums">
          <span className="font-medium">{formatNumber(value)}</span> <span className="text-muted">({formatPercent(share)})</span>
        </span>
      </div>
      <Progress value={share} />
    </li>
  )
}

export function CartRecoveryView() {
  const t = useT()
  const status = useShopifyStatus()
  const connected = !!status.data?.connected
  const [range, setRange] = useState<AnalyticsRange>("30d")
  const dates = rangeParams(range)
  const stats = useQuery({ queryKey: ["shopify", "stats", dates], queryFn: () => shopifyApi.stats(dates), enabled: connected })
  const carts = useQuery({ queryKey: ["shopify", "abandoned", "latest"], queryFn: () => shopifyApi.abandonedCheckouts({ per_page: 8 }), enabled: connected })
  const s = stats.data
  const currency = (s?.currency || status.data?.currency || "USD").toUpperCase()
  const cash = (n: number) => formatCurrency(n, currency)

  return (
    <>
      <PageHeader title="Cart recovery" description="Carts left in your Shopify checkout, and how many came back after a WhatsApp reminder." actions={connected ? <RangeSelect value={range} onChange={setRange} /> : undefined} />
      <AnalyticsNav />
      {status.isLoading ? (
        <Skeleton className="h-32" />
      ) : !connected ? (
        <ShopifyConnectionCard description="Abandoned carts come from a Shopify store. Connect yours to see what you win back." />
      ) : stats.error ? (
        <ErrorState error={stats.error} onRetry={() => stats.refetch()} />
      ) : (
        <>
          <div className="mb-6 grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <StatCard label="Abandoned carts" value={s?.carts.total} hint={s ? t("Worth {amount}", { amount: cash(s.abandoned_value ?? 0) }) : undefined} loading={stats.isLoading} icon={<ShoppingCart />} />
            <StatCard label="Reminders sent" value={s?.carts.reminded} loading={stats.isLoading} icon={<Send />} tone="info" />
            <StatCard label="Recovered" value={s?.carts.recovered} loading={stats.isLoading} icon={<Undo2 />} tone="accent" />
            <StatCard label="Recovered revenue" value={s?.recovered_revenue} format={cash} loading={stats.isLoading} icon={<Wallet />} tone="warning" />
          </div>
          <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
            <Card>
              <CardHeader title="From cart to order" description="Share of all abandoned carts in this period." />
              <CardBody>
                {stats.isLoading || !s ? (
                  <SkeletonRows rows={3} />
                ) : s.carts.total === 0 ? (
                  <EmptyState compact icon={<ShoppingCart />} title="No abandoned carts in this period" />
                ) : (
                  <ul className="space-y-4">
                    <Step label="Got a reminder" value={s.carts.reminded ?? 0} of={s.carts.total} />
                    <Step label="Came back after a reminder" value={s.carts.recovered} of={s.carts.total} />
                    <Step label="Ordered without one" value={s.carts.completed} of={s.carts.total} />
                  </ul>
                )}
              </CardBody>
            </Card>
            <Card>
              <CardHeader
                title="Latest carts"
                action={
                  <Link href="/commerce/abandoned-carts" className="inline-flex items-center gap-1 text-[13px] font-medium text-primary hover:underline">
                    {t("All carts")} <ArrowRight className="size-3.5" />
                  </Link>
                }
              />
              <CardBody>
                {carts.isLoading ? (
                  <SkeletonRows rows={4} />
                ) : carts.error ? (
                  <ErrorState error={carts.error} onRetry={() => carts.refetch()} />
                ) : !carts.data?.items.length ? (
                  <EmptyState compact icon={<ShoppingCart />} title="No carts yet" />
                ) : (
                  <ul className="divide-y divide-border">
                    {carts.data.items.map((c) => (
                      <li key={c.id} className="flex items-center gap-3 py-2.5 text-sm">
                        <span className="min-w-0 flex-1">
                          <span className="block truncate font-medium">{c.customer_name ?? t("Guest")}</span>
                          <span className="block text-xs text-muted">{timeAgo(c.created_at)}</span>
                        </span>
                        <span className="tabular-nums">{formatCurrency(Number(c.total_price ?? 0), (c.currency || currency).toUpperCase())}</span>
                        <StatusBadge status={c.status} />
                      </li>
                    ))}
                  </ul>
                )}
              </CardBody>
            </Card>
          </div>
        </>
      )}
    </>
  )
}
