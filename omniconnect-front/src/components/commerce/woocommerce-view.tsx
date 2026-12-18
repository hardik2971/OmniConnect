"use client"

import { useEffect, useRef, useState } from "react"
import Link from "next/link"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import { Plug, RefreshCw, Store, Unplug } from "lucide-react"
import { Badge, StatusBadge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input, Select } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { Switch } from "@/components/ui/switch"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { ErrorState } from "@/components/shared/states"
import { confirm } from "@/components/shared/confirm"
import { CommerceNav } from "@/components/commerce/commerce-nav"
import { money } from "@/components/commerce/commerce-shared"
import { wooApi, type WooOrder, type WooStatus } from "@/api/commerce.api"
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import { formatDate, formatNumber, humanize, timeAgo } from "@/lib/utils"
import { T, useT } from "@/lib/i18n"
import { canAccess } from "@/lib/rbac"
import { useRoles } from "@/store/auth-store"

const ORDER_STATUSES = ["pending", "on-hold", "processing", "completed", "cancelled", "refunded", "failed"]

function ConnectForm() {
  const [url, setUrl] = useState("")
  const [key, setKey] = useState("")
  const [secret, setSecret] = useState("")
  const [tried, setTried] = useState(false)
  const connect = useMutate(() => wooApi.connect({ store_url: url.trim(), consumer_key: key.trim(), consumer_secret: secret.trim() }), {
    success: "Store connected. Products and orders are being copied.",
    invalidate: [["woocommerce"], ["products"]],
  })
  const bad = {
    url: !url.trim() ? "Enter your store address" : /^http:\/\//i.test(url.trim()) ? "The address has to start with https://" : undefined,
    key: !key.trim().startsWith("ck_") ? "It starts with ck_" : undefined,
    secret: !secret.trim().startsWith("cs_") ? "It starts with cs_" : undefined,
  }
  return (
    <form
      className="grid grid-cols-1 gap-4 sm:grid-cols-2"
      autoComplete="off"
      onSubmit={(e) => {
        e.preventDefault()
        setTried(true)
        if (!bad.url && !bad.key && !bad.secret) connect.mutate(undefined)
      }}
    >
      <Field label="Store address" htmlFor="woo-url" required className="sm:col-span-2" error={tried ? bad.url : undefined}>
        <Input id="woo-url" value={url} onChange={(e) => setUrl(e.target.value)} placeholder="https://yourstore.com" />
      </Field>
      <Field label="Consumer key" htmlFor="woo-key" required error={tried ? bad.key : undefined}>
        <Input id="woo-key" value={key} onChange={(e) => setKey(e.target.value)} placeholder="ck_…" autoComplete="off" spellCheck={false} />
      </Field>
      <Field label="Consumer secret" htmlFor="woo-secret" required error={tried ? bad.secret : undefined}>
        <Input id="woo-secret" type="password" value={secret} onChange={(e) => setSecret(e.target.value)} placeholder="cs_…" autoComplete="new-password" />
      </Field>
      <div className="flex flex-col gap-3 sm:col-span-2 sm:flex-row sm:items-center sm:justify-between">
        <p className="text-[13px] text-muted"><T>In WooCommerce, open Settings, Advanced, REST API. Add a key with Read/Write access and paste both parts here. We store them encrypted.</T></p>
        <Button type="submit" loading={connect.isPending} className="shrink-0">
          <Plug /> Connect store
        </Button>
      </div>
    </form>
  )
}

function StoreCard({ s, canManage }: { s: WooStatus; canManage: boolean }) {
  const t = useT()
  const running = s.sync_status === "running"
  const inv = { invalidate: [["woocommerce"]] }
  const sync = useMutate(() => wooApi.sync(), inv)
  const settings = useMutate((v: boolean) => wooApi.settings({ order_messages: v }), { success: "Saved", ...inv })
  const disconnect = useMutate(() => wooApi.disconnect(), { success: "Store disconnected", invalidate: [["woocommerce"], ["products"]] })
  return (
    <div className="space-y-5">
      <div className="flex flex-col gap-3 sm:flex-row sm:items-center">
        <span className="flex size-10 shrink-0 items-center justify-center rounded-xl bg-success-soft text-success">
          <Store className="size-5" />
        </span>
        <div className="min-w-0 flex-1 text-sm">
          <a href={s.store_url} target="_blank" rel="noreferrer" className="block truncate font-medium hover:underline">
            {s.store_name ?? s.store_url}
          </a>
          <p className="text-muted">
            {t("{products} products, {orders} orders", { products: formatNumber(s.products_count ?? 0), orders: formatNumber(s.orders_count ?? 0) })}
            {s.currency ? `, ${s.currency}` : ""}
            {running ? `. ${t("Copying now…")}` : s.last_synced_at ? `. ${t("Updated {time}", { time: timeAgo(s.last_synced_at) })}` : ""}
          </p>
        </div>
        {canManage && (
        <div className="flex gap-2">
          <Button variant="outline" size="sm" loading={sync.isPending || running} onClick={() => sync.mutate(undefined)}>
            <RefreshCw /> {running ? "Syncing" : "Sync now"}
          </Button>
          <Button
            variant="outline"
            size="sm"
            loading={disconnect.isPending}
            onClick={async () => {
              if (await confirm({ title: "Disconnect this store?", description: "New products and orders stop arriving. Those already copied stay, and you can edit the products here.", danger: true, confirmLabel: "Disconnect" }))
                disconnect.mutate(undefined)
            }}
          >
            <Unplug /> Disconnect
          </Button>
        </div>
        )}
      </div>
      {s.sync_status === "failed" && (
        <p role="alert" className="rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">
          {t("The last sync failed.")} {s.sync_error ?? t("Try again.")}
        </p>
      )}
      <div className="flex items-start gap-3 border-t border-border pt-4">
        <Switch checked={!!s.order_messages} disabled={!canManage || settings.isPending} onCheckedChange={(v) => settings.mutate(v)} label={t("Send order updates on WhatsApp")} />
        <div className="text-sm">
          <p className="font-medium">{t("Send order updates on WhatsApp")}</p>
          <p className="text-muted">
            {t("Customers hear from you when an order is placed, prepared, completed, cancelled or refunded.")} {t("Which of these go out, and their templates, are set in")}{" "}
            <Link href="/commerce/order-automations" className="font-medium text-primary hover:underline">
              {t("Order automations")}
            </Link>
            {t(". Turn this on only if your checkout tells customers they'll get WhatsApp messages.")}{!canManage && ` ${t("Only administrators can change this.")}`}
          </p>
        </div>
      </div>
    </div>
  )
}

function OrderDialog({ order, onClose }: { order: WooOrder | null; onClose: () => void }) {
  const t = useT()
  return (
    <Dialog open={!!order} onClose={onClose} title={order ? t("Order {ref}", { ref: `#${order.order_number}` }) : ""} description={order?.ordered_at ? formatDate(order.ordered_at, true) : undefined}>
      {order && (
        <div className="space-y-4 text-sm">
          <div className="flex flex-wrap gap-2">
            <StatusBadge status={order.status} />
            {order.payment_method && <Badge>{order.payment_method}</Badge>}
          </div>
          <div>
            <p className="font-medium">{order.customer_name ?? t("Guest")}</p>
            <p className="text-muted">{[order.customer_phone, order.email].filter(Boolean).join(", ")}</p>
          </div>
          <ul className="divide-y divide-border rounded-xl border border-border">
            {(order.line_items ?? []).map((i, k) => (
              <li key={k} className="flex justify-between gap-3 px-3 py-2">
                <span>
                  {i.quantity} × {i.name}
                </span>
                <span className="tabular-nums">{money(i.total, order.currency, "USD")}</span>
              </li>
            ))}
            {Number(order.discount_total) > 0 && (
              <li className="flex justify-between gap-3 px-3 py-2 text-muted">
                <span>{t("Discount, already taken off")}</span>
                <span className="tabular-nums">{money(order.discount_total, order.currency, "USD")}</span>
              </li>
            )}
            <li className="flex justify-between gap-3 px-3 py-2 font-semibold">
              <span>{t("Total with shipping and tax")}</span>
              <span className="tabular-nums">{money(order.total_price, order.currency, "USD")}</span>
            </li>
          </ul>
        </div>
      )}
    </Dialog>
  )
}

export function WooCommerceView() {
  const t = useT()
  const qc = useQueryClient()
  const status = useQuery({ queryKey: ["woocommerce", "status"], queryFn: wooApi.status, refetchInterval: (q) => (q.state.data?.sync_status === "running" ? 3000 : false) })
  const s = status.data
  const canManage = canAccess(useRoles(), "settings") // connect, sync, settings and disconnect are administrator-only
  const [filter, setFilter] = useState("")
  const [open, setOpen] = useState<WooOrder | null>(null)
  const list = useList<WooOrder>(["woocommerce", "orders"], (p) => wooApi.orders(p), { enabled: !!s?.connected, filters: { status: filter || undefined } })

  // A finished sync brought new rows.
  const was = useRef<string | undefined>(undefined)
  useEffect(() => {
    if (was.current === "running" && s?.sync_status !== "running") {
      qc.invalidateQueries({ queryKey: ["woocommerce", "orders"] })
      qc.invalidateQueries({ queryKey: ["products"] })
    }
    was.current = s?.sync_status
  }, [s?.sync_status, qc])

  return (
    <>
      <PageHeader title="WooCommerce" description="Copy products and orders from your WooCommerce store, use your discount codes there and send order updates on WhatsApp." />
      <CommerceNav />
      <Card className="mb-6">
        <CardHeader
          title={s?.connected ? "Your store" : "Connect your store"}
          description={s?.connected ? undefined : "You need the WooCommerce plugin and an administrator account in WordPress."}
          action={s ? <StatusBadge status={s.connected ? "connected" : "disconnected"} /> : undefined}
        />
        <CardBody>{status.isLoading ? <Skeleton className="h-24" /> : status.error ? <ErrorState error={status.error} onRetry={() => status.refetch()} /> : s?.connected ? <StoreCard s={s} canManage={canManage} /> : canManage ? <ConnectForm /> : <p className="text-sm text-muted">{t("Ask an administrator to connect your WooCommerce store.")}</p>}</CardBody>
      </Card>
      {s?.connected && (
        <DataTable<WooOrder>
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
          sort={list.sort}
          onSortChange={list.setSort}
          onRowClick={setOpen}
          toolbar={
            <Select aria-label={t("Status")} value={filter} onChange={(e) => setFilter(e.target.value)} className="h-9 w-40">
              <option value="">Any status</option>
              {ORDER_STATUSES.map((v) => (
                <option key={v} value={v}>
                  {humanize(v)}
                </option>
              ))}
            </Select>
          }
          empty={{ title: filter ? "No orders match" : "No orders yet", description: filter ? undefined : "Orders from the last 90 days and every new one show up here." }}
          columns={[
            {
              key: "order",
              header: "Order",
              cell: (o) => (
                <div>
                  <p className="font-medium">#{o.order_number}</p>
                  <p className="text-xs text-muted">
                    {(o.line_items ?? []).length === 1 ? t("1 item") : t("{n} items", { n: (o.line_items ?? []).length })}
                  </p>
                </div>
              ),
            },
            {
              key: "customer_name",
              header: "Customer",
              sortable: true,
              cell: (o) => (
                <div className="min-w-0">
                  {o.contact_id ? (
                    <Link href={`/contacts/details?id=${o.contact_id}`} onClick={(e) => e.stopPropagation()} className="hover:underline">
                      {o.customer_name ?? t("Guest")}
                    </Link>
                  ) : (
                    <p>{o.customer_name ?? t("Guest")}</p>
                  )}
                  <p className="truncate text-xs text-muted">{o.customer_phone ?? o.email}</p>
                </div>
              ),
            },
            { key: "total_price", header: "Total", sortable: true, cell: (o) => <span className="tabular-nums">{money(o.total_price, o.currency, s.currency ?? "USD")}</span> },
            { key: "status", header: "Status", hideOnMobile: true, cell: (o) => <StatusBadge status={o.status} /> },
            { key: "ordered_at", header: "Placed", sortable: true, hideOnMobile: true, cell: (o) => <span className="text-muted">{o.ordered_at ? formatDate(o.ordered_at, true) : "—"}</span> },
          ]}
        />
      )}
      <OrderDialog order={open} onClose={() => setOpen(null)} />
    </>
  )
}
