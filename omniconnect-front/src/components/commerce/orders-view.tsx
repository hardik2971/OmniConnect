"use client"

import { useMemo, useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { Banknote, Check, CreditCard, Download, Eye, MoreHorizontal, Plus, QrCode, RefreshCw, Trash2, Undo2 } from "lucide-react"
import { toast } from "sonner"
import { Badge, StatusBadge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input, Select, Textarea } from "@/components/ui/input"
import { Menu } from "@/components/ui/menu"
import { Switch } from "@/components/ui/switch"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { confirm } from "@/components/shared/confirm"
import { CommerceNav } from "@/components/commerce/commerce-nav"
import { ContactPicker, money, orderRef, useStoreCurrency } from "@/components/commerce/commerce-shared"
import { ORDER_PAYMENT_STATUSES, ORDER_STATUSES, discountsApi, ordersApi, productsApi, type NewOrderBody, type OrderStatus } from "@/api/commerce.api"
import { useDebounce } from "@/hooks/use-debounce"
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import { errorMessage } from "@/lib/http"
import { downloadBlob, formatDate, humanize } from "@/lib/utils"
import { useT } from "@/lib/i18n"
import type { Contact, Order, Product } from "@/types/models"

type Line = { product_id: string; quantity: string }

function unitPrice(p: Product): number {
  const sale = Number(p.sale_price ?? 0)
  return sale > 0 ? sale : Number(p.price ?? 0)
}

function NewOrderDialog({ open, onClose }: { open: boolean; onClose: () => void }) {
  const t = useT()
  const currency = useStoreCurrency()
  const products = useQuery({ queryKey: ["products", "order-picker"], queryFn: () => productsApi.list({ per_page: 100, sort: "name", order: "asc" }), enabled: open })
  const [contact, setContact] = useState<Contact | null>(null)
  const [lines, setLines] = useState<Line[]>([{ product_id: "", quantity: "1" }])
  const [shipping, setShipping] = useState("")
  const [address, setAddress] = useState("")
  const [note, setNote] = useState("")
  const [status, setStatus] = useState<OrderStatus>("pending")
  const [paid, setPaid] = useState<"unpaid" | "paid">("unpaid")
  const [method, setMethod] = useState<"" | "online" | "cod">("")
  const [notify, setNotify] = useState(false)
  const [errors, setErrors] = useState<Record<string, string>>({})

  const catalog = useMemo(() => (products.data?.items ?? []).filter((p) => p.is_active !== false && Number(p.price ?? 0) > 0), [products.data])
  const byId = useMemo(() => new Map(catalog.map((p) => [p.id, p])), [catalog])
  const chosen = lines.filter((l) => l.product_id && Number(l.quantity) > 0)
  const lineCurrency = chosen.length ? (byId.get(chosen[0].product_id)?.currency ?? currency) : currency
  const subtotal = chosen.reduce((sum, l) => sum + unitPrice(byId.get(l.product_id)!) * Number(l.quantity), 0)
  const [discount, setDiscount] = useState("")
  const typed = useDebounce(discount.trim(), 400)
  const checkParams = { code: typed, subtotal, currency: lineCurrency, contact_id: contact?.id }
  const check = useQuery({ queryKey: ["discount-codes", "check", checkParams], queryFn: () => discountsApi.check(checkParams), enabled: open && !!typed && subtotal > 0 })
  const result = discount.trim() && typed === discount.trim() && subtotal > 0 ? check.data : undefined
  const total = subtotal - (result?.amount ?? 0) + (Number(shipping) || 0)

  const reset = () => {
    setContact(null)
    setLines([{ product_id: "", quantity: "1" }])
    setShipping("")
    setAddress("")
    setNote("")
    setStatus("pending")
    setPaid("unpaid")
    setMethod("")
    setNotify(false)
    setDiscount("")
    setErrors({})
  }
  const close = () => {
    reset()
    onClose()
  }

  const create = useMutate((body: NewOrderBody) => ordersApi.create(body), {
    success: "Order created",
    invalidate: [["orders"], ["products"]],
    onSuccess: close,
  })

  const submit = () => {
    const errs: Record<string, string> = {}
    if (!contact) errs.contact = "Choose the customer"
    if (chosen.length === 0) errs.items = "Add at least one product"
    const currencies = new Set(chosen.map((l) => byId.get(l.product_id)?.currency ?? currency))
    if (currencies.size > 1) errs.items = "All products in an order must use the same currency"
    if (result && !result.valid) errs.discount = result.error ?? "This code can't be used"
    setErrors(errs)
    if (Object.keys(errs).length) return
    create.mutate({
      contact_id: contact!.id,
      items: chosen.map((l) => ({ product_id: l.product_id, quantity: Math.floor(Number(l.quantity)) })),
      discount_code: discount.trim() || null,
      shipping_amount: shipping ? Number(shipping) : null,
      shipping_address: address.trim() || null,
      note: note.trim() || null,
      status,
      payment_status: paid,
      payment_method: method || null,
      notify,
    })
  }

  return (
    <Dialog
      open={open}
      onClose={close}
      title="New order"
      description="Record an order taken by phone, in a chat or in person."
      size="lg"
      footer={
        <>
          <Button variant="ghost" onClick={close}>
            Cancel
          </Button>
          <Button loading={create.isPending} onClick={submit}>
            Create order
          </Button>
        </>
      }
    >
      <div className="space-y-5">
        <Field label="Customer" required error={errors.contact}>
          <ContactPicker value={contact} onChange={setContact} invalid={!!errors.contact} />
        </Field>

        <Field label="Items" required error={errors.items}>
          <div className="space-y-2">
            {lines.map((l, i) => {
              const p = byId.get(l.product_id)
              return (
                <div key={i} className="flex items-center gap-2">
                  <Select
                    aria-label={t("Product {n}", { n: i + 1 })}
                    value={l.product_id}
                    onChange={(e) => setLines(lines.map((x, j) => (j === i ? { ...x, product_id: e.target.value } : x)))}
                    className="min-w-0"
                  >
                    <option value="">{products.isLoading ? t("Loading products…") : catalog.length ? t("Choose a product…") : t("No priced products in your catalog")}</option>
                    {catalog.map((c) => (
                      <option key={c.id} value={c.id}>
                        {c.name} · {money(unitPrice(c), c.currency, currency)}
                        {c.stock !== null && c.stock !== undefined ? ` · ${t("{n} in stock", { n: c.stock })}` : ""}
                      </option>
                    ))}
                  </Select>
                  <Input
                    aria-label={t("Quantity {n}", { n: i + 1 })}
                    type="number"
                    min={1}
                    step={1}
                    value={l.quantity}
                    onChange={(e) => setLines(lines.map((x, j) => (j === i ? { ...x, quantity: e.target.value } : x)))}
                    className="w-20"
                  />
                  <span className="hidden w-24 text-right text-sm tabular-nums text-muted sm:block">
                    {p ? money(unitPrice(p) * (Number(l.quantity) || 0), p.currency, currency) : "—"}
                  </span>
                  <Button
                    variant="ghost"
                    size="icon-sm"
                    aria-label={t("Remove item {n}", { n: i + 1 })}
                    disabled={lines.length === 1}
                    onClick={() => setLines(lines.filter((_, j) => j !== i))}
                  >
                    <Trash2 />
                  </Button>
                </div>
              )
            })}
            <Button variant="outline" size="sm" onClick={() => setLines([...lines, { product_id: "", quantity: "1" }])}>
              <Plus /> Add item
            </Button>
          </div>
        </Field>

        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <Field label="Shipping charge" htmlFor="order-shipping">
            <Input id="order-shipping" type="number" min={0} step="0.01" value={shipping} onChange={(e) => setShipping(e.target.value)} placeholder="0.00" />
          </Field>
          <Field label="Status" htmlFor="order-status">
            <Select id="order-status" value={status} onChange={(e) => setStatus(e.target.value as OrderStatus)}>
              {ORDER_STATUSES.map((s) => (
                <option key={s} value={s}>
                  {humanize(s)}
                </option>
              ))}
            </Select>
          </Field>
          <Field label="Payment" htmlFor="order-paid">
            <Select id="order-paid" value={paid} onChange={(e) => setPaid(e.target.value as "unpaid" | "paid")}>
              <option value="unpaid">Not paid yet</option>
              <option value="paid">Already paid</option>
            </Select>
          </Field>
          <Field label="Payment method" htmlFor="order-method">
            <Select id="order-method" value={method} onChange={(e) => setMethod(e.target.value as "" | "online" | "cod")}>
              <option value="">Not decided</option>
              <option value="online">Online</option>
              <option value="cod">Cash on delivery</option>
            </Select>
          </Field>
          <Field
            label="Discount code"
            htmlFor="order-discount"
            className="sm:col-span-2"
            error={result && !result.valid ? (result.error ?? undefined) : undefined}
            hint={
              result?.valid ? (
                <span className="inline-flex items-center gap-1 text-success">
                  <Check className="size-3.5" /> {result.label}
                </span>
              ) : (
                "Optional."
              )
            }
          >
            <Input id="order-discount" value={discount} maxLength={32} onChange={(e) => setDiscount(e.target.value.toUpperCase())} />
          </Field>
          <Field label="Shipping address" htmlFor="order-address" className="sm:col-span-2">
            <Textarea id="order-address" value={address} onChange={(e) => setAddress(e.target.value)} className="min-h-[72px]" />
          </Field>
          <Field label="Notes" htmlFor="order-note" className="sm:col-span-2">
            <Textarea id="order-note" value={note} onChange={(e) => setNote(e.target.value)} className="min-h-[72px]" placeholder="Visible to your team" />
          </Field>
        </div>

        <div className="flex flex-col gap-3 rounded-xl bg-surface-2/60 p-4 sm:flex-row sm:items-center sm:justify-between">
          <label className="flex items-center gap-3 text-sm">
            <Switch checked={notify} onCheckedChange={setNotify} label={t("Send the order confirmation on WhatsApp")} />
            {t("Send the order confirmation on WhatsApp")}
          </label>
          <div className="text-right text-sm">
            <p className="text-muted">{t("Subtotal")} {money(subtotal, lineCurrency, currency)}</p>
            {!!result?.amount && <p className="text-muted">{t("Discount")} -{money(result.amount, lineCurrency, currency)}</p>}
            <p className="text-base font-semibold tabular-nums">{t("Total")} {money(total, lineCurrency, currency)}</p>
          </div>
        </div>
      </div>
    </Dialog>
  )
}

function OrderDetails({ order, onClose, currency }: { order: Order | null; onClose: () => void; currency: string }) {
  const t = useT()
  return (
    <Dialog open={!!order} onClose={onClose} title={order ? t("Order {ref}", { ref: orderRef(order.id) }) : ""} description={order ? formatDate(order.ordered_at ?? order.created_at, true) : undefined} size="md">
      {order && (
        <div className="space-y-4 text-sm">
          <div className="flex flex-wrap gap-2">
            <StatusBadge status={order.status} />
            <StatusBadge status={order.payment_status ?? "unpaid"} />
            {order.payment_method && <Badge>{order.payment_method === "cod" ? t("Cash on delivery") : t(humanize(order.payment_method))}</Badge>}
            <Badge>{order.source === "manual" ? t("Added manually") : t("WhatsApp catalog")}</Badge>
          </div>
          <div>
            <p className="font-medium">{order.contact_name ?? t("Unknown customer")}</p>
            {order.contact_phone && <p className="text-muted">{order.contact_phone}</p>}
          </div>
          <ul className="divide-y divide-border rounded-xl border border-border">
            {(order.items ?? []).map((i, k) => (
              <li key={i.id ?? k} className="flex justify-between gap-3 px-3 py-2">
                <span>
                  {i.quantity} × {i.name ?? i.retailer_id ?? t("Item")}
                </span>
                <span className="tabular-nums">{money(Number(i.price) * i.quantity, i.currency ?? order.currency, currency)}</span>
              </li>
            ))}
            {order.discount_code && (
              <li className="flex justify-between gap-3 px-3 py-2 text-muted">
                <span>{t("Discount ({code})", { code: order.discount_code })}</span>
                <span className="tabular-nums">-{money(order.discount_amount, order.currency, currency)}</span>
              </li>
            )}
            {Number(order.shipping_amount ?? 0) > 0 && (
              <li className="flex justify-between gap-3 px-3 py-2 text-muted">
                <span>{t("Shipping")}</span>
                <span className="tabular-nums">{money(order.shipping_amount, order.currency, currency)}</span>
              </li>
            )}
            <li className="flex justify-between gap-3 px-3 py-2 font-semibold">
              <span>{t("Total")}</span>
              <span className="tabular-nums">{money(order.total_amount, order.currency, currency)}</span>
            </li>
          </ul>
          {order.shipping_address && (
            <div>
              <p className="text-[13px] font-medium text-muted">{t("Shipping address")}</p>
              <p className="whitespace-pre-line">{order.shipping_address}</p>
            </div>
          )}
          {order.note && (
            <div>
              <p className="text-[13px] font-medium text-muted">{t("Notes")}</p>
              <p className="whitespace-pre-line">{order.note}</p>
            </div>
          )}
          {order.payment_link_url && (
            <a href={order.payment_link_url} target="_blank" rel="noreferrer" className="text-sm font-medium text-primary hover:underline">
              {t("Open payment link")}
            </a>
          )}
        </div>
      )}
    </Dialog>
  )
}

export function OrdersView() {
  const t = useT()
  const currency = useStoreCurrency()
  const [status, setStatus] = useState("")
  const [payment, setPayment] = useState("")
  const [creating, setCreating] = useState(false)
  const [viewing, setViewing] = useState<Order | null>(null)
  const [refunding, setRefunding] = useState<Order | null>(null)
  const [refundAmount, setRefundAmount] = useState("")
  const [exporting, setExporting] = useState(false)
  const list = useList<Order>(["orders"], (p) => ordersApi.list(p), { filters: { status: status || undefined, payment_status: payment || undefined } })

  const inv = { invalidate: [["orders"]] }
  const setOrderStatus = useMutate((v: { id: string; status: OrderStatus }) => ordersApi.setStatus(v.id, v.status), { success: "Order status updated", ...inv })
  const payReq = useMutate((v: { id: string; kind: "payment_link" | "qr_code" }) => ordersApi.paymentRequest(v.id, v.kind), {
    success: "Payment request sent to the customer",
    ...inv,
  })
  const refreshPay = useMutate((id: string) => ordersApi.refreshPayment(id), {
    success: (o) => (o?.payment_status === "paid" ? "Payment confirmed" : "No payment received yet"),
    ...inv,
  })
  const cod = useMutate((id: string) => ordersApi.codCollected(id), { success: "Marked as paid in cash", ...inv })
  const refund = useMutate((v: { id: string; amount?: number }) => ordersApi.refund(v.id, v.amount ? { amount: v.amount } : undefined), {
    success: "Refund issued",
    ...inv,
    onSuccess: () => setRefunding(null),
  })

  const exportOrders = async () => {
    setExporting(true)
    try {
      const res = await ordersApi.export({ search: list.search || undefined, status: status || undefined, payment_status: payment || undefined })
      downloadBlob(new Blob([res.csv], { type: "text/csv;charset=utf-8" }), res.filename || `orders-${new Date().toISOString().slice(0, 10)}.csv`)
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setExporting(false)
    }
  }

  return (
    <>
      <PageHeader
        title="Orders"
        description="Orders placed from your WhatsApp catalog, plus the ones you add yourself."
        actions={
          <>
            <Button variant="outline" onClick={exportOrders} loading={exporting}>
              <Download /> Export CSV
            </Button>
            <Button onClick={() => setCreating(true)}>
              <Plus /> New order
            </Button>
          </>
        }
      />
      <CommerceNav />
      <DataTable<Order>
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
        searchPlaceholder="Search by customer name or number"
        onRowClick={setViewing}
        toolbar={
          <>
            <Select aria-label={t("Order status")} value={status} onChange={(e) => { setStatus(e.target.value); list.setPage(1) }} className="h-9 w-40">
              <option value="">All statuses</option>
              {ORDER_STATUSES.map((s) => <option key={s} value={s}>{humanize(s)}</option>)}
            </Select>
            <Select aria-label={t("Payment status")} value={payment} onChange={(e) => { setPayment(e.target.value); list.setPage(1) }} className="h-9 w-40">
              <option value="">All payments</option>
              {ORDER_PAYMENT_STATUSES.map((s) => <option key={s} value={s}>{humanize(s)}</option>)}
            </Select>
          </>
        }
        empty={{
          title: "No orders yet",
          description: "Orders customers place in WhatsApp appear here. You can also add one yourself.",
          action: (
            <Button size="sm" onClick={() => setCreating(true)}>
              <Plus /> New order
            </Button>
          ),
        }}
        columns={[
          {
            key: "order",
            header: "Order",
            cell: (o) => (
              <div>
                <p className="font-medium">{orderRef(o.id)}</p>
                <p className="text-xs text-muted">{formatDate(o.ordered_at ?? o.created_at, true)}</p>
              </div>
            ),
          },
          {
            key: "customer",
            header: "Customer",
            cell: (o) => (
              <div>
                <p>{o.contact_name ?? t("Unknown")}</p>
                {o.contact_phone && <p className="text-xs text-muted">{o.contact_phone}</p>}
              </div>
            ),
          },
          {
            key: "items",
            header: "Items",
            hideOnMobile: true,
            cell: (o) => (
              <span className="line-clamp-2 text-muted">{(o.items ?? []).map((i) => `${i.quantity}× ${i.name ?? i.retailer_id ?? t("Item")}`).join(", ") || "—"}</span>
            ),
          },
          { key: "total", header: "Total", cell: (o) => <span className="font-medium tabular-nums">{money(o.total_amount, o.currency, currency)}</span> },
          {
            key: "status",
            header: "Status",
            cell: (o) => (
              <div onClick={(e) => e.stopPropagation()}>
                <Select
                  aria-label={t("Change order status")}
                  value={o.status}
                  onChange={(e) => setOrderStatus.mutate({ id: o.id, status: e.target.value as OrderStatus })}
                  className="h-8 w-36 text-[13px]"
                >
                  {[...new Set([o.status, ...ORDER_STATUSES])].map((s) => <option key={s} value={s}>{humanize(s)}</option>)}
                </Select>
              </div>
            ),
          },
          {
            key: "payment",
            header: "Payment",
            cell: (o) => (
              <div className="flex flex-col items-start gap-1">
                <StatusBadge status={o.payment_status ?? "unpaid"} />
                {o.payment_method && <Badge>{o.payment_method === "cod" ? t("Cash on delivery") : t(humanize(o.payment_method))}</Badge>}
              </div>
            ),
          },
          {
            key: "actions",
            header: <span className="sr-only">{t("Actions")}</span>,
            className: "w-12 text-right",
            cell: (o) => {
              const unpaid = (o.payment_status ?? "unpaid") === "unpaid"
              return (
                <div onClick={(e) => e.stopPropagation()}>
                  <Menu
                    portal
                    trigger={(p) => (
                      <Button variant="ghost" size="icon-sm" aria-label="Order actions" {...p}>
                        <MoreHorizontal />
                      </Button>
                    )}
                    items={[
                      { label: "View details", icon: <Eye />, onSelect: () => setViewing(o) },
                      { label: "Send payment link", icon: <CreditCard />, onSelect: () => payReq.mutate({ id: o.id, kind: "payment_link" }), hidden: !unpaid },
                      { label: "Send payment QR code", icon: <QrCode />, onSelect: () => payReq.mutate({ id: o.id, kind: "qr_code" }), hidden: !unpaid },
                      { label: "Check payment status", icon: <RefreshCw />, onSelect: () => refreshPay.mutate(o.id), hidden: !unpaid },
                      {
                        label: "Mark paid in cash",
                        icon: <Banknote />,
                        hidden: !unpaid,
                        onSelect: async () => {
                          if (await confirm({ title: "Mark this order as paid in cash?", description: "Use this when cash on delivery has been collected.", confirmLabel: "Mark paid" }))
                            cod.mutate(o.id)
                        },
                      },
                      {
                        label: "Refund",
                        icon: <Undo2 />,
                        danger: true,
                        hidden: o.payment_status !== "paid" || o.payment_method === "cod",
                        onSelect: () => {
                          setRefundAmount("")
                          setRefunding(o)
                        },
                      },
                    ]}
                  />
                </div>
              )
            },
          },
        ]}
      />
      <NewOrderDialog open={creating} onClose={() => setCreating(false)} />
      <OrderDetails order={viewing} onClose={() => setViewing(null)} currency={currency} />
      <Dialog
        open={!!refunding}
        onClose={() => setRefunding(null)}
        title="Refund order"
        description={refunding ? t("Order {ref} for {amount}", { ref: orderRef(refunding.id), amount: money(refunding.total_amount, refunding.currency, currency) }) : undefined}
        size="sm"
        footer={
          <>
            <Button variant="ghost" onClick={() => setRefunding(null)}>Cancel</Button>
            <Button
              variant="danger"
              loading={refund.isPending}
              onClick={() => refunding && refund.mutate({ id: refunding.id, amount: refundAmount ? Number(refundAmount) : undefined })}
            >
              Issue refund
            </Button>
          </>
        }
      >
        {refunding?.payment_provider === "creem" ? (
          <p className="text-sm text-muted">{t("Creem refunds the full amount to the customer.")}</p>
        ) : (
          <Field label="Refund amount" hint="Leave empty to refund the full amount.">
            <Input type="number" min={1} step="0.01" value={refundAmount} onChange={(e) => setRefundAmount(e.target.value)} placeholder={String(Number(refunding?.total_amount ?? 0))} />
          </Field>
        )}
      </Dialog>
    </>
  )
}
