"use client"

import { Badge } from "@/components/ui/badge"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { CommerceNav } from "@/components/commerce/commerce-nav"
import { ShopifyConnectionCard, useShopifyStatus } from "@/components/commerce/shopify-shared"
import { shopifyApi } from "@/api/commerce.api"
import { useList } from "@/hooks/use-list"
import { formatCurrency, formatDate, timeAgo } from "@/lib/utils"

type Cart = Awaited<ReturnType<typeof shopifyApi.abandonedCheckouts>>["items"][number]

export function AbandonedCartsView() {
  const status = useShopifyStatus()
  const connected = !!status.data?.connected
  const list = useList<Cart>(["shopify", "abandoned"], (p) => shopifyApi.abandonedCheckouts(p), { enabled: connected })

  return (
    <>
      <PageHeader title="Abandoned carts" description="Shoppers who left checkout, and whether a WhatsApp reminder brought them back." />
      <CommerceNav />
      {!connected ? (
        <ShopifyConnectionCard />
      ) : (
        <DataTable<Cart>
          rows={list.items}
          rowKey={(c) => c.id}
          loading={list.isLoading}
          fetching={list.isFetching}
          error={list.error}
          onRetry={() => list.refetch()}
          pagination={list.pagination}
          onPageChange={list.setPage}
          search={list.search}
          onSearch={list.setSearch}
          searchPlaceholder="Search shoppers"
          empty={{ title: "No abandoned carts", description: "Carts left at checkout show up here with their recovery status." }}
          columns={[
            {
              key: "customer",
              header: "Shopper",
              cell: (c) => (
                <div>
                  <p className="font-medium">{c.customer_name ?? "Guest"}</p>
                  {c.phone && <p className="text-xs text-muted">{c.phone}</p>}
                </div>
              ),
            },
            { key: "value", header: "Cart value", cell: (c) => <span className="tabular-nums">{formatCurrency(Number(c.total_price), c.currency)}</span> },
            {
              key: "reminder",
              header: "Reminder",
              cell: (c) => (c.reminder_sent_at ? <span className="text-muted">Sent {timeAgo(c.reminder_sent_at)}</span> : <Badge>Not sent</Badge>),
            },
            { key: "recovered", header: "Outcome", cell: (c) => (c.recovered ? <Badge tone="success" dot>Recovered</Badge> : <Badge tone="warning" dot>Open</Badge>) },
            { key: "date", header: "Abandoned", hideOnMobile: true, cell: (c) => <span className="text-muted">{formatDate(c.created_at, true)}</span> },
          ]}
        />
      )}
    </>
  )
}
