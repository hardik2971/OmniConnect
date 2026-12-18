"use client"

import { useState } from "react"
import Link from "next/link"
import { useQuery } from "@tanstack/react-query"
import { Banknote, ExternalLink, Eye, ShoppingCart, Undo2, Wallet } from "lucide-react"
import { Badge, StatusBadge } from "@/components/ui/badge"
import { Button, buttonClass } from "@/components/ui/button"
import { Select } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { StatCard } from "@/components/shared/stat-card"
import { CommerceNav } from "@/components/commerce/commerce-nav"
import { ShopifyConnectionCard, useShopifyStatus } from "@/components/commerce/shopify-shared"
import { ShopifyOrderSheet, ShopifyOrdersSyncCard } from "@/components/commerce/shopify-orders"
import { shopifyApi, type ShopifyOrder } from "@/api/commerce.api"
import { useList } from "@/hooks/use-list"
import { formatCurrency, formatDate, humanize, timeAgo } from "@/lib/utils"
import { useT } from "@/lib/i18n"

const PAYMENT = ["paid", "pending", "partially_paid", "refunded", "partially_refunded", "voided"]
const FULFILLMENT = ["unfulfilled", "partial", "fulfilled"]
const COD_STATUSES = ["pending", "confirmed", "cancelled"]

export function ShopifyOrdersView() {
  const t = useT()
  const status = useShopifyStatus()
  const connected = !!status.data?.connected
  const [cod, setCod] = useState("")
  const [payment, setPayment] = useState("")
  const [fulfillment, setFulfillment] = useState("")
  const [open, setOpen] = useState<string | null>(null)
  const stats = useQuery({ queryKey: ["shopify", "stats"], queryFn: () => shopifyApi.stats(), enabled: connected })
  const list = useList<ShopifyOrder>(["shopify", "orders"], (p) => shopifyApi.orders(p), { enabled: connected, filters: { cod_status: cod || undefined, financial_status: payment || undefined, fulfillment_status: fulfillment || undefined } })
  const s = stats.data
  // Store figures are in the shop's currency (from the stats, else the connected shop).
  const currency = (s?.currency || status.data?.currency || "USD").toUpperCase()

  return (
    <>
      <PageHeader title="Shopify orders" description="Orders from your Shopify store, with the WhatsApp updates sent for each." />
      <CommerceNav />
      {status.isLoading ? (
        <Skeleton className="h-32" />
      ) : !connected ? (
        <ShopifyConnectionCard description="Connect your Shopify store to sync its orders and send order updates on WhatsApp." />
      ) : (
        <>
          <div className="mb-6 grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <StatCard label="Orders" value={s?.orders.total} loading={stats.isLoading} icon={<ShoppingCart />} />
            <StatCard label="Revenue" value={s?.revenue} format={(n) => formatCurrency(n, currency)} loading={stats.isLoading} icon={<Wallet />} tone="accent" />
            <StatCard
              label="COD awaiting confirmation"
              value={s?.orders.cod_pending}
              hint={s ? t("{confirmed} confirmed · {cancelled} cancelled", { confirmed: s.orders.cod_confirmed, cancelled: s.orders.cod_cancelled }) : undefined}
              loading={stats.isLoading}
              icon={<Banknote />}
              tone="warning"
            />
            <StatCard label="Carts recovered" value={s?.carts.recovered} hint={s ? t("of {n} abandoned", { n: s.carts.total }) : undefined} loading={stats.isLoading} icon={<Undo2 />} tone="info" />
          </div>
          <ShopifyOrdersSyncCard />
          <ShopifyOrderSheet id={open} onClose={() => setOpen(null)} />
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
            searchPlaceholder="Search order, customer or email"
            toolbar={
              <>
                <Select aria-label={t("Payment")} value={payment} onChange={(e) => setPayment(e.target.value)} className="h-9 w-40">
                  <option value="">Any payment</option>
                  {PAYMENT.map((v) => <option key={v} value={v}>{humanize(v)}</option>)}
                </Select>
                <Select aria-label={t("Fulfillment")} value={fulfillment} onChange={(e) => setFulfillment(e.target.value)} className="h-9 w-40">
                  <option value="">Any fulfillment</option>
                  {FULFILLMENT.map((v) => <option key={v} value={v}>{humanize(v)}</option>)}
                </Select>
                <Select aria-label={t("Cash on delivery")} value={cod} onChange={(e) => setCod(e.target.value)} className="h-9 w-40">
                  <option value="">All orders</option>
                  {COD_STATUSES.map((c) => <option key={c} value={c}>{t("COD {status}", { status: t(humanize(c)).toLowerCase() })}</option>)}
                </Select>
              </>
            }
            empty={{ title: "No Shopify orders yet", description: "New store orders come in by themselves. Use Sync orders to copy recent ones." }}
            columns={[
              {
                key: "order",
                header: "Order",
                cell: (o) => (
                  <div>
                    <p className="font-medium">#{o.order_number ?? o.id.slice(0, 8)}</p>
                    {typeof o.item_count === "number" && <p className="text-xs text-muted">{o.item_count === 1 ? t("1 item") : t("{n} items", { n: o.item_count })}</p>}
                  </div>
                ),
              },
              {
                key: "customer",
                header: "Customer",
                cell: (o) => (
                  <div>
                    {o.contact_id ? (
                      <Link href={`/contacts/details?id=${o.contact_id}`} className="hover:underline">
                        {o.customer_name ?? t("Guest")}
                      </Link>
                    ) : (
                      <p>{o.customer_name ?? t("Guest")}</p>
                    )}
                    {o.customer_phone && <p className="text-xs text-muted">{o.customer_phone}</p>}
                  </div>
                ),
              },
              { key: "total", header: "Total", cell: (o) => <span className="tabular-nums">{formatCurrency(Number(o.total_price ?? 0), (o.currency || currency).toUpperCase())}</span> },
              {
                key: "payment",
                header: "Payment",
                cell: (o) => (
                  <div className="flex flex-col items-start gap-1">
                    <StatusBadge status={o.financial_status ?? "pending"} />
                    {o.is_cod && <Badge>{o.cod_status ? t("COD {status}", { status: t(humanize(o.cod_status)).toLowerCase() }) : "COD"}</Badge>}
                  </div>
                ),
              },
              { key: "fulfillment", header: "Fulfillment", hideOnMobile: true, cell: (o) => <StatusBadge status={o.fulfillment_status ?? "unfulfilled"} /> },
              {
                key: "whatsapp",
                header: "WhatsApp",
                hideOnMobile: true,
                cell: (o) => (
                  <span className="text-xs text-muted">
                    {o.shipment_sent_at ? t("Shipping update {time}", { time: timeAgo(o.shipment_sent_at) }) : o.confirmation_sent_at ? t("Confirmation {time}", { time: timeAgo(o.confirmation_sent_at) }) : t("No message yet")}
                  </span>
                ),
              },
              { key: "date", header: "Placed", hideOnMobile: true, cell: (o) => <span className="text-muted">{formatDate(o.placed_at ?? o.created_at, true)}</span> },
              {
                key: "link",
                header: <span className="sr-only">{t("Order page")}</span>,
                className: "text-right",
                cell: (o) => (
                  <div className="flex justify-end gap-1">
                    <Button variant="ghost" size="sm" aria-label={t("View order {ref}", { ref: o.order_number ?? "" })} onClick={() => setOpen(o.id)}>
                      <Eye />
                    </Button>
                    {o.order_status_url && (
                      <a href={o.order_status_url} target="_blank" rel="noreferrer" className={buttonClass("ghost", "sm")} aria-label={t("Open order status page")}>
                        <ExternalLink />
                      </a>
                    )}
                  </div>
                ),
              },
            ]}
          />
        </>
      )}
    </>
  )
}
