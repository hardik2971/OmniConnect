"use client"

import { useQuery } from "@tanstack/react-query"
import { DollarSign, ShoppingCart, Undo2, Users } from "lucide-react"
import { StatusBadge } from "@/components/ui/badge"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { StatCard } from "@/components/shared/stat-card"
import { CommerceNav } from "@/components/commerce/commerce-nav"
import { ShopifyConnectionCard, useShopifyStatus } from "@/components/commerce/shopify-shared"
import { shopifyApi, type ShopifyOrder } from "@/api/commerce.api"
import { useList } from "@/hooks/use-list"
import { formatCurrency, formatDate } from "@/lib/utils"

export function ShopifyOrdersView() {
  const status = useShopifyStatus()
  const connected = !!status.data?.connected
  const stats = useQuery({ queryKey: ["shopify", "stats"], queryFn: shopifyApi.stats, enabled: connected })
  const list = useList<ShopifyOrder>(["shopify", "orders"], (p) => shopifyApi.orders(p), { enabled: connected })
  const s = stats.data ?? {}

  return (
    <>
      <PageHeader title="Shopify orders" description="Orders from your Shopify store, with the WhatsApp updates sent for each." />
      <CommerceNav />
      <ShopifyConnectionCard />
      {connected && (
        <>
          <div className="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <StatCard label="Orders" value={s.orders ?? s.total_orders} loading={stats.isLoading} icon={<ShoppingCart />} />
            <StatCard label="Revenue" value={s.revenue ?? s.total_revenue} format={(n) => formatCurrency(n)} loading={stats.isLoading} icon={<DollarSign />} tone="accent" />
            <StatCard label="Messages sent" value={s.messages_sent ?? s.notifications_sent} loading={stats.isLoading} icon={<Users />} tone="info" />
            <StatCard label="Carts recovered" value={s.recovered_carts ?? s.carts_recovered} loading={stats.isLoading} icon={<Undo2 />} tone="warning" />
          </div>
          <DataTable<ShopifyOrder>
            rows={list.items}
            rowKey={(o) => o.id}
            loading={list.isLoading}
            fetching={list.isFetching}
            error={list.error}
            onRetry={() => list.refetch()}
            pagination={list.pagination}
            onPageChange={list.setPage}
            search={list.search}
            onSearch={list.setSearch}
            searchPlaceholder="Search orders"
            empty={{ title: "No Shopify orders yet", description: "New store orders sync here automatically." }}
            columns={[
              { key: "order", header: "Order", cell: (o) => <span className="font-medium">{o.name ?? `#${o.order_number ?? o.id}`}</span> },
              {
                key: "customer",
                header: "Customer",
                cell: (o) => (
                  <div>
                    <p>{o.customer_name ?? "Guest"}</p>
                    {o.customer_phone && <p className="text-xs text-muted">{o.customer_phone}</p>}
                  </div>
                ),
              },
              { key: "total", header: "Total", cell: (o) => <span className="tabular-nums">{formatCurrency(Number(o.total_price), o.currency)}</span> },
              { key: "payment", header: "Payment", cell: (o) => <StatusBadge status={o.financial_status ?? "pending"} /> },
              { key: "fulfillment", header: "Fulfillment", hideOnMobile: true, cell: (o) => <StatusBadge status={o.fulfillment_status ?? "unfulfilled"} /> },
              { key: "date", header: "Placed", hideOnMobile: true, cell: (o) => <span className="text-muted">{formatDate(o.created_at, true)}</span> },
            ]}
          />
        </>
      )}
    </>
  )
}
