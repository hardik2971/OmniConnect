"use client"

import { useState } from "react"
import Link from "next/link"
import { useQuery } from "@tanstack/react-query"
import { ArrowUpRight, Eye, RefreshCw, Truck } from "lucide-react"
import { Badge, StatusBadge, type Tone } from "@/components/ui/badge"
import { Button, buttonClass } from "@/components/ui/button"
import { Select } from "@/components/ui/input"
import { DataTable } from "@/components/shared/data-table"
import { DateFilter } from "@/components/shared/date-filter"
import { PageHeader } from "@/components/shared/page-header"
import { CommerceNav } from "@/components/commerce/commerce-nav"
import { useStoreCurrency } from "@/components/commerce/commerce-shared"
import { ShopifyOrderSheet } from "@/components/commerce/shopify-orders"
import { ReconnectShopifyButton, useShopifyStatus } from "@/components/commerce/shopify-shared"
import { allOrdersApi, shopifyApi, wooApi, type AnyOrder, type OrderSource } from "@/api/commerce.api"
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import { formatCurrency, formatDate, timeAgo } from "@/lib/utils"
import { useT } from "@/lib/i18n"

const SOURCES: Record<OrderSource, { label: string; tone: Tone; page: string }> = {
  own: { label: "WhatsApp and manual", tone: "primary", page: "/commerce/orders" },
  shopify: { label: "Shopify", tone: "success", page: "/commerce/shopify-orders" },
  woocommerce: { label: "WooCommerce", tone: "accent", page: "/commerce/woocommerce" },
}
const PAYMENT = ["paid", "pending", "refunded", "voided"]
const FULFILLMENT = ["unfulfilled", "partial", "fulfilled"]
const STATUS = ["open", "completed", "cancelled"]

/** Every order from every store in one list. Each store keeps its own page too. */
export function AllOrdersView() {
  const t = useT()
  const currency = useStoreCurrency()
  const shopify = useShopifyStatus()
  const woo = useQuery({ queryKey: ["woocommerce", "status"], queryFn: wooApi.status, staleTime: 60_000 })
  const [source, setSource] = useState<"" | OrderSource>("")
  const [payment, setPayment] = useState("")
  const [fulfillment, setFulfillment] = useState("")
  const [status, setStatus] = useState("")
  const [from, setFrom] = useState("")
  const [to, setTo] = useState("")
  const [open, setOpen] = useState<string | null>(null)
  const sync = useQuery({ queryKey: ["shopify", "order-sync"], queryFn: shopifyApi.orderSync, enabled: !!shopify.data?.connected, refetchInterval: (s) => (s.state.data?.syncing ? 3000 : false) })
  const startSync = useMutate(() => shopifyApi.syncOrders(), { success: "Copying your Shopify orders", invalidate: [["shopify", "order-sync"]] })
  const list = useList<AnyOrder>(["all-orders"], (p) => allOrdersApi.list(p), {
    filters: {
      source: source || undefined,
      payment_status: payment || undefined,
      fulfillment_status: fulfillment || undefined,
      status: status || undefined,
      from_date: from || undefined,
      to_date: to || undefined,
    },
    pollWhile: () => !!sync.data?.syncing,
  })
  const filtered = !!(source || payment || fulfillment || status || from || to || list.search)
  const s = sync.data

  const syncButton = shopify.data?.connected ? (
    s?.needs_permission ? (
      <ReconnectShopifyButton variant="outline" label="Reconnect Shopify" title={t("Shopify has to allow reading orders once")} />
    ) : (
      <Button
        size="sm"
        loading={startSync.isPending || !!s?.syncing}
        onClick={() => startSync.mutate(undefined)}
        title={s?.last_synced_at ? t("Copies your Shopify orders from the last {days} days. Last copied {time}", { days: s?.history_days ?? 60, time: timeAgo(s.last_synced_at) }) : t("Copies your Shopify orders from the last {days} days", { days: s?.history_days ?? 60 })}
      >
        <RefreshCw /> Sync Shopify orders
      </Button>
    )
  ) : undefined

  return (
    <>
      <PageHeader
        title="All orders"
        description={t("Orders from WhatsApp, the ones you add yourself{stores}, in one list.", { stores: `${shopify.data?.connected ? ", Shopify" : ""}${woo.data?.connected ? ", WooCommerce" : ""}` })}
        actions={syncButton}
      />
      <CommerceNav />
      <DataTable<AnyOrder>
        rows={list.items}
        rowKey={(o) => `${o.source}:${o.id}`}
        loading={list.isLoading}
        fetching={list.isFetching}
        error={list.error}
        onRetry={() => list.refetch()}
        pagination={list.pagination}
        onPageChange={list.setPage}
        search={list.search}
        onSearch={list.setSearch}
        searchPlaceholder="Search order, customer, phone or email"
        toolbar={
          <>
            <Select aria-label={t("Store")} value={source} onChange={(e) => setSource(e.target.value as "" | OrderSource)} className="h-9 w-44">
              <option value="">All stores</option>
              {(Object.keys(SOURCES) as OrderSource[]).map((k) => (
                <option key={k} value={k}>
                  {SOURCES[k].label}
                </option>
              ))}
            </Select>
            <Select aria-label={t("Status")} value={status} onChange={(e) => setStatus(e.target.value)} className="h-9 w-36">
              <option value="">Any status</option>
              {STATUS.map((v) => (
                <option key={v} value={v}>
                  {v === "open" ? "Open" : v === "completed" ? "Completed" : "Cancelled"}
                </option>
              ))}
            </Select>
            <Select aria-label={t("Payment")} value={payment} onChange={(e) => setPayment(e.target.value)} className="h-9 w-36">
              <option value="">Any payment</option>
              {PAYMENT.map((v) => (
                <option key={v} value={v}>
                  {v === "paid" ? "Paid" : v === "pending" ? "Not paid yet" : v === "refunded" ? "Refunded" : "Voided"}
                </option>
              ))}
            </Select>
            <Select aria-label={t("Fulfillment")} value={fulfillment} onChange={(e) => setFulfillment(e.target.value)} className="h-9 w-40">
              <option value="">Any fulfillment</option>
              {FULFILLMENT.map((v) => (
                <option key={v} value={v}>
                  {v === "unfulfilled" ? "Unfulfilled" : v === "partial" ? "Partly fulfilled" : "Fulfilled"}
                </option>
              ))}
            </Select>
            <DateFilter
              from={from}
              to={to}
              onChange={(f, t) => {
                setFrom(f)
                setTo(t)
              }}
            />
          </>
        }
        empty={
          filtered
            ? { title: "No orders match", description: "Try other filters." }
            : { title: "No orders yet", description: "Orders from WhatsApp and your connected stores show up here." }
        }
        columns={[
          {
            key: "order",
            header: "Order",
            cell: (o) => (
              <div>
                <p className="font-medium">{o.number ?? "—"}</p>
                <p className="text-xs text-muted">{formatDate(o.placed_at, true)}</p>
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
                {(o.email || o.customer_phone) && <p className="text-xs text-muted">{o.email ?? o.customer_phone}</p>}
              </div>
            ),
          },
          { key: "store", header: "Store", hideOnMobile: true, cell: (o) => <Badge tone={SOURCES[o.source].tone}>{t(SOURCES[o.source].label)}</Badge> },
          {
            key: "items",
            header: "Items",
            hideOnMobile: true,
            cell: (o) => <span className="text-muted tabular-nums">{o.item_count === 1 ? t("1 item") : t("{n} items", { n: o.item_count })}</span>,
          },
          {
            key: "total",
            header: "Total",
            cell: (o) => <span className="tabular-nums">{o.total === null ? "—" : formatCurrency(o.total, (o.currency || currency).toUpperCase())}</span>,
          },
          {
            key: "payment",
            header: "Payment",
            cell: (o) => (
              <div className="flex flex-col items-start gap-1">
                <StatusBadge status={o.payment_status === "pending" ? "unpaid" : o.payment_status} />
                {o.is_cod && <Badge>COD</Badge>}
              </div>
            ),
          },
          {
            key: "fulfillment",
            header: "Fulfillment",
            hideOnMobile: true,
            cell: (o) => <StatusBadge status={o.status === "cancelled" ? "cancelled" : o.fulfillment_status} />,
          },
          {
            key: "actions",
            header: <span className="sr-only">{t("Actions")}</span>,
            className: "text-right",
            cell: (o) =>
              o.source === "shopify" ? (
                <div className="flex justify-end gap-1">
                  {o.can_fulfil && (
                    <Button variant="ghost" size="sm" aria-label={t("Mark {order} as fulfilled", { order: o.number ?? t("order") })} title={t("Mark as fulfilled")} onClick={() => setOpen(o.id)}>
                      <Truck />
                    </Button>
                  )}
                  <Button variant="ghost" size="sm" aria-label={t("View {order}", { order: o.number ?? t("order") })} onClick={() => setOpen(o.id)}>
                    <Eye />
                  </Button>
                </div>
              ) : (
                <Link href={SOURCES[o.source].page} className={buttonClass("ghost", "sm")} aria-label={t("Open {store} orders", { store: t(SOURCES[o.source].label) })} title={t("Open {store} orders", { store: t(SOURCES[o.source].label) })}>
                  <ArrowUpRight />
                </Link>
              ),
          },
        ]}
      />
      <ShopifyOrderSheet id={open} onClose={() => setOpen(null)} />
    </>
  )
}
