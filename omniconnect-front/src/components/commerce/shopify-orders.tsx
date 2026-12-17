"use client"

import { useEffect, useRef, useState } from "react"
import Link from "next/link"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import { ExternalLink, PackageCheck, RefreshCw, Truck } from "lucide-react"
import { toast } from "sonner"
import { Badge, StatusBadge } from "@/components/ui/badge"
import { Button, buttonClass } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Sheet } from "@/components/ui/dialog"
import { Field, Input } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { Switch } from "@/components/ui/switch"
import { ErrorState } from "@/components/shared/states"
import { shopifyApi, type ShopifyAddress, type ShopifyOrderDetail } from "@/api/commerce.api"
import { useMutate } from "@/hooks/use-mutate"
import { errorMessage } from "@/lib/http"
import { translate } from "@/lib/i18n"
import { formatCurrency, formatDate, formatNumber, humanize, timeAgo } from "@/lib/utils"

/** Sends the merchant to Shopify to approve the permissions we added since they connected. */
export async function reconnectShopify() {
  try {
    window.location.assign((await shopifyApi.reconnect()).url)
  } catch (e) {
    toast.error(translate(errorMessage(e)))
  }
}

// ─── Copy of past orders ─────────────────────────────────────────────────────

/** Copies past orders from the store (Shopify gives the last 60 days) and shows how it went. */
export function ShopifyOrdersSyncCard() {
  const qc = useQueryClient()
  const q = useQuery({ queryKey: ["shopify", "order-sync"], queryFn: shopifyApi.orderSync, refetchInterval: (s) => (s.state.data?.syncing ? 3000 : false) })
  const sync = useMutate(() => shopifyApi.syncOrders(), { invalidate: [["shopify", "order-sync"]] })
  const d = q.data
  const was = useRef(false)
  useEffect(() => {
    // A run just ended: the order lists change.
    if (was.current && !d?.syncing) {
      qc.invalidateQueries({ queryKey: ["shopify", "orders"] })
      qc.invalidateQueries({ queryKey: ["shopify", "stats"] })
      qc.invalidateQueries({ queryKey: ["all-orders"] })
    }
    was.current = !!d?.syncing
  }, [d?.syncing, qc])

  return (
    <Card className="mb-6">
      <CardHeader
        title="Past orders"
        description={`Copies orders you already have in Shopify. Shopify only gives orders from the last ${d?.history_days ?? 60} days. New orders come in by themselves.`}
      />
      <CardBody>
        {q.isLoading ? (
          <Skeleton className="h-12" />
        ) : q.error || !d ? (
          <ErrorState error={q.error} onRetry={() => q.refetch()} />
        ) : (
          <div className="flex flex-col gap-3 sm:flex-row sm:items-center">
            <div className="flex-1 text-sm">
              <p className="font-medium">{formatNumber(d.orders_count)} orders here</p>
              <p className={d.error && !d.syncing ? "text-danger" : "text-muted"}>
                {d.needs_permission
                  ? "Shopify has to allow reading orders once. Reconnect the store and approve it."
                  : d.syncing
                    ? `Copying now… ${formatNumber(d.imported_count)} so far`
                    : d.error
                      ? d.error
                      : d.last_synced_at
                        ? `Copied ${timeAgo(d.last_synced_at)} (${formatNumber(d.imported_count)} orders read)`
                        : "Not copied yet."}
              </p>
            </div>
            {d.needs_permission ? (
              <Button size="sm" onClick={reconnectShopify}>
                <RefreshCw /> Reconnect store
              </Button>
            ) : (
              <Button size="sm" variant="outline" loading={sync.isPending || d.syncing} onClick={() => sync.mutate(undefined)}>
                <RefreshCw /> Sync orders
              </Button>
            )}
          </div>
        )}
      </CardBody>
    </Card>
  )
}

// ─── Order detail ────────────────────────────────────────────────────────────

function Address({ title, a }: { title: string; a?: ShopifyAddress | null }) {
  if (!a) return null
  const name = a.name || [a.first_name, a.last_name].filter(Boolean).join(" ")
  const lines = [name, a.company, a.address1, a.address2, [a.zip, a.city].filter(Boolean).join(" "), [a.province, a.country].filter(Boolean).join(", "), a.phone].filter(Boolean)
  if (!lines.length) return null
  return (
    <div>
      <h3 className="mb-1 text-xs font-medium text-muted">{title}</h3>
      <address className="text-sm not-italic">
        {lines.map((l, i) => (
          <span key={i} className="block">
            {l}
          </span>
        ))}
      </address>
    </div>
  )
}

function FulfilForm({ order, onDone }: { order: ShopifyOrderDetail; onDone: () => void }) {
  const [number, setNumber] = useState("")
  const [company, setCompany] = useState("")
  const [url, setUrl] = useState("")
  const [notify, setNotify] = useState(true)
  const fulfil = useMutate(
    () => shopifyApi.fulfil(order.id, { tracking_number: number.trim() || undefined, tracking_company: company.trim() || undefined, tracking_url: url.trim() || undefined, notify_customer: notify }),
    { success: "Order marked as fulfilled", invalidate: [["shopify", "order", order.id], ["shopify", "orders"], ["all-orders"]], onSuccess: onDone },
  )
  const urlError = url.trim() && !/^https?:\/\/\S+$/i.test(url.trim()) ? "Enter a full link, starting with https://" : null

  if (order.fulfil_needs_permission)
    return (
      <div className="rounded-xl border border-warning/40 bg-warning-soft p-3 text-sm">
        <p>Shopify has to allow managing fulfilments once before you can mark orders as fulfilled here. Reconnect the store and approve it.</p>
        <Button size="sm" className="mt-2" onClick={reconnectShopify}>
          <RefreshCw /> Reconnect store
        </Button>
      </div>
    )

  return (
    <form
      className="space-y-3"
      onSubmit={(e) => {
        e.preventDefault()
        fulfil.mutate(undefined)
      }}
    >
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
        <Field label="Tracking number" htmlFor="fulfil-number" hint="Optional.">
          <Input id="fulfil-number" value={number} maxLength={255} onChange={(e) => setNumber(e.target.value)} />
        </Field>
        <Field label="Carrier" htmlFor="fulfil-company" hint="Optional.">
          <Input id="fulfil-company" value={company} maxLength={255} onChange={(e) => setCompany(e.target.value)} placeholder="DHL Express" />
        </Field>
      </div>
      <Field label="Tracking link" htmlFor="fulfil-url" hint="Optional." error={urlError ?? undefined}>
        <Input id="fulfil-url" type="url" value={url} maxLength={2048} onChange={(e) => setUrl(e.target.value)} placeholder="https://" />
      </Field>
      <label className="flex items-center gap-3 text-sm">
        <Switch checked={notify} onCheckedChange={setNotify} label="Email the customer" />
        Shopify emails the customer that it has shipped
      </label>
      <Button type="submit" loading={fulfil.isPending} disabled={!!urlError}>
        <Truck /> Mark as fulfilled
      </Button>
    </form>
  )
}

/** A Shopify order: items, totals, customer, addresses, payment and fulfilment, and "mark as fulfilled". */
export function ShopifyOrderSheet({ id, onClose }: { id: string | null; onClose: () => void }) {
  const q = useQuery({ queryKey: ["shopify", "order", id], queryFn: () => shopifyApi.order(id!), enabled: !!id })
  const o = q.data
  const cur = (o?.currency || "USD").toUpperCase()
  const m = (v: string | number | null | undefined) => (v === null || v === undefined || v === "" ? null : formatCurrency(Number(v), cur))
  const totals = o
    ? ([
        ["Subtotal", m(o.details.subtotal_price)],
        ["Discounts", Number(o.details.total_discounts) > 0 ? `− ${m(o.details.total_discounts)}` : null],
        ["Shipping", m(o.details.total_shipping)],
        ["Tax", m(o.details.total_tax)],
      ].filter(([, v]) => v) as [string, string][])
    : []

  return (
    <Sheet open={!!id} onClose={onClose} title={o ? `Order ${o.order_number ?? ""}` : "Order"} className="w-[min(520px,94vw)]">
      {q.isLoading ? (
        <div className="space-y-3 p-5">
          <Skeleton className="h-6 w-40" />
          <Skeleton className="h-32" />
          <Skeleton className="h-24" />
        </div>
      ) : q.error || !o ? (
        <div className="p-5">
          <ErrorState error={q.error} onRetry={() => q.refetch()} />
        </div>
      ) : (
        <div className="space-y-6 p-5">
          <div className="flex flex-wrap items-center gap-2">
            <StatusBadge status={o.financial_status ?? "pending"} />
            <StatusBadge status={o.cancelled_at ? "cancelled" : (o.fulfillment_status ?? "unfulfilled")} />
            {o.is_cod && <Badge>Cash on delivery</Badge>}
            <span className="ml-auto text-xs text-muted">Placed {formatDate(o.placed_at ?? o.created_at, true)}</span>
          </div>

          <section>
            <h3 className="mb-2 text-sm font-semibold">Items</h3>
            <ul className="divide-y divide-border rounded-xl border border-border">
              {(o.line_items ?? []).map((li, i) => (
                <li key={i} className="flex items-center gap-3 p-3">
                  {li.image_url ? (
                    // eslint-disable-next-line @next/next/no-img-element
                    <img src={li.image_url} alt="" className="size-10 shrink-0 rounded-lg border border-border object-cover" />
                  ) : (
                    <span className="size-10 shrink-0 rounded-lg bg-surface-2" />
                  )}
                  <div className="min-w-0 flex-1 text-sm">
                    <p className="truncate font-medium">{li.title ?? "Item"}</p>
                    <p className="text-xs text-muted">{[li.variant_title, li.sku && `SKU ${li.sku}`].filter(Boolean).join(" · ")}</p>
                  </div>
                  <span className="text-sm tabular-nums text-muted">
                    {li.quantity} × {m(li.price) ?? "—"}
                  </span>
                </li>
              ))}
            </ul>
            <dl className="mt-3 space-y-1 text-sm">
              {totals.map(([label, value]) => (
                <div key={label} className="flex justify-between text-muted">
                  <dt>{label}</dt>
                  <dd className="tabular-nums">{value}</dd>
                </div>
              ))}
              <div className="flex justify-between font-semibold">
                <dt>Total</dt>
                <dd className="font-display tabular-nums">{m(o.total_price) ?? "—"}</dd>
              </div>
            </dl>
          </section>

          <section className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div>
              <h3 className="mb-1 text-xs font-medium text-muted">Customer</h3>
              <div className="text-sm">
                {o.contact_id ? (
                  <Link href={`/contacts/details?id=${o.contact_id}`} className="font-medium hover:underline">
                    {o.customer_name ?? "Guest"}
                  </Link>
                ) : (
                  <p className="font-medium">{o.customer_name ?? "Guest"}</p>
                )}
                {o.email && <p className="text-muted">{o.email}</p>}
                {o.customer_phone && <p className="text-muted">{o.customer_phone}</p>}
                {o.payment_gateway && <p className="mt-1 text-xs text-muted">Paid with {humanize(o.payment_gateway)}</p>}
              </div>
            </div>
            <Address title="Ships to" a={o.details.shipping_address} />
            <Address title="Billing address" a={o.details.billing_address} />
          </section>

          {(o.details.note || (o.details.tags?.length ?? 0) > 0) && (
            <section className="space-y-2 text-sm">
              {o.details.note && <p className="rounded-xl bg-surface-2 p-3">{o.details.note}</p>}
              {!!o.details.tags?.length && (
                <div className="flex flex-wrap gap-1">
                  {o.details.tags.map((t) => (
                    <Badge key={t}>{t}</Badge>
                  ))}
                </div>
              )}
            </section>
          )}

          <section>
            <h3 className="mb-2 text-sm font-semibold">Fulfilment</h3>
            {o.tracking?.number || o.tracking?.url ? (
              <p className="mb-3 text-sm">
                <PackageCheck className="mr-1.5 inline size-4 text-success" />
                {[o.tracking.company, o.tracking.number].filter(Boolean).join(" ")}
                {o.tracking.url && (
                  <a href={o.tracking.url} target="_blank" rel="noreferrer" className="ml-2 text-primary hover:underline">
                    Track
                  </a>
                )}
              </p>
            ) : null}
            {o.can_fulfil ? (
              <FulfilForm order={o} onDone={() => q.refetch()} />
            ) : (
              <p className="text-sm text-muted">{o.cancelled_at ? "This order was cancelled." : "Nothing left to fulfil."}</p>
            )}
          </section>

          <div className="flex flex-wrap gap-2 border-t border-border pt-4">
            <a href={o.admin_url} target="_blank" rel="noreferrer" className={buttonClass("outline", "sm")}>
              <ExternalLink /> Open in Shopify
            </a>
            {o.order_status_url && (
              <a href={o.order_status_url} target="_blank" rel="noreferrer" className={buttonClass("ghost", "sm")}>
                <ExternalLink /> Customer&apos;s order page
              </a>
            )}
          </div>
        </div>
      )}
    </Sheet>
  )
}
