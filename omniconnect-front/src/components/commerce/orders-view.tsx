"use client"

import { useState } from "react"
import { Banknote, CreditCard, Download, MoreHorizontal, RefreshCw, Undo2 } from "lucide-react"
import { toast } from "sonner"
import { Badge, StatusBadge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input, Select } from "@/components/ui/input"
import { Menu } from "@/components/ui/menu"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { confirm } from "@/components/shared/confirm"
import { CommerceNav } from "@/components/commerce/commerce-nav"
import { ordersApi } from "@/api/commerce.api"
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import { errorMessage } from "@/lib/http"
import { downloadBlob, formatCurrency, formatDate, humanize } from "@/lib/utils"
import type { Order } from "@/types/models"

const ORDER_STATUSES = ["pending", "confirmed", "processing", "shipped", "delivered", "cancelled"]
const PAYMENT_STATUSES = ["unpaid", "pending", "paid", "refunded", "failed"]

export function OrdersView() {
  const [status, setStatus] = useState("")
  const [payment, setPayment] = useState("")
  const [refunding, setRefunding] = useState<Order | null>(null)
  const [refundAmount, setRefundAmount] = useState("")
  const [exporting, setExporting] = useState(false)
  const list = useList<Order>(["orders"], (p) => ordersApi.list(p), { filters: { status: status || undefined, payment_status: payment || undefined } })

  const inv = { invalidate: [["orders"]] }
  const setOrderStatus = useMutate((v: { id: string; status: string }) => ordersApi.setStatus(v.id, v.status), { success: "Order status updated", ...inv })
  const payReq = useMutate((id: string) => ordersApi.paymentRequest(id), { success: "Payment request sent to the customer", ...inv })
  const refreshPay = useMutate((id: string) => ordersApi.refreshPayment(id), { success: "Payment status refreshed", ...inv })
  const cod = useMutate((id: string) => ordersApi.codCollected(id), { success: "Marked cash on delivery as collected", ...inv })
  const refund = useMutate((v: { id: string; amount?: number }) => ordersApi.refund(v.id, { amount: v.amount }), {
    success: "Refund issued",
    ...inv,
    onSuccess: () => setRefunding(null),
  })

  const exportOrders = async () => {
    setExporting(true)
    try {
      const blob = await ordersApi.export({ status: status || undefined, payment_status: payment || undefined })
      downloadBlob(blob, `orders-${new Date().toISOString().slice(0, 10)}.csv`)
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
        description="Orders placed through WhatsApp carts, catalogs and checkout."
        actions={
          <Button variant="outline" onClick={exportOrders} loading={exporting}>
            <Download /> Export CSV
          </Button>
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
        searchPlaceholder="Search orders or customers"
        toolbar={
          <>
            <Select aria-label="Order status" value={status} onChange={(e) => { setStatus(e.target.value); list.setPage(1) }} className="h-9 w-40">
              <option value="">All statuses</option>
              {ORDER_STATUSES.map((s) => <option key={s} value={s}>{humanize(s)}</option>)}
            </Select>
            <Select aria-label="Payment status" value={payment} onChange={(e) => { setPayment(e.target.value); list.setPage(1) }} className="h-9 w-40">
              <option value="">All payments</option>
              {PAYMENT_STATUSES.map((s) => <option key={s} value={s}>{humanize(s)}</option>)}
            </Select>
          </>
        }
        empty={{ title: "No orders yet", description: "Orders customers place in WhatsApp will appear here." }}
        columns={[
          {
            key: "order",
            header: "Order",
            cell: (o) => (
              <div>
                <p className="font-medium">#{o.order_number ?? o.id.slice(0, 8)}</p>
                <p className="text-xs text-muted">{formatDate(o.created_at, true)}</p>
              </div>
            ),
          },
          {
            key: "customer",
            header: "Customer",
            cell: (o) => (
              <div>
                <p>{o.contact?.name ?? "Unknown"}</p>
                {o.contact?.phone && <p className="text-xs text-muted">{o.contact.phone}</p>}
              </div>
            ),
          },
          {
            key: "items",
            header: "Items",
            hideOnMobile: true,
            cell: (o) => <span className="text-muted">{(o.items ?? []).map((i) => `${i.quantity}× ${i.name}`).join(", ") || "—"}</span>,
          },
          { key: "total", header: "Total", cell: (o) => <span className="font-medium tabular-nums">{formatCurrency(o.total, o.currency)}</span> },
          {
            key: "status",
            header: "Status",
            cell: (o) => (
              <Select
                aria-label="Change order status"
                value={o.status}
                onChange={(e) => setOrderStatus.mutate({ id: o.id, status: e.target.value })}
                className="h-8 w-36 text-[13px]"
              >
                {[...new Set([o.status, ...ORDER_STATUSES])].map((s) => <option key={s} value={s}>{humanize(s)}</option>)}
              </Select>
            ),
          },
          {
            key: "payment",
            header: "Payment",
            cell: (o) => (
              <div className="flex flex-col items-start gap-1">
                <StatusBadge status={o.payment_status ?? "unpaid"} />
                {o.payment_method && <Badge>{humanize(o.payment_method)}</Badge>}
              </div>
            ),
          },
          {
            key: "actions",
            header: <span className="sr-only">Actions</span>,
            className: "w-12 text-right",
            cell: (o) => (
              <Menu
                trigger={(p) => (
                  <Button variant="ghost" size="icon-sm" aria-label="Order actions" {...p}>
                    <MoreHorizontal />
                  </Button>
                )}
                items={[
                  { label: "Send payment request", icon: <CreditCard />, onSelect: () => payReq.mutate(o.id), hidden: o.payment_status === "paid" },
                  { label: "Refresh payment status", icon: <RefreshCw />, onSelect: () => refreshPay.mutate(o.id) },
                  {
                    label: "Mark COD collected",
                    icon: <Banknote />,
                    hidden: o.payment_status === "paid",
                    onSelect: async () => {
                      if (await confirm({ title: "Mark cash on delivery as collected?", description: "The order will be marked as paid.", confirmLabel: "Mark collected" })) cod.mutate(o.id)
                    },
                  },
                  {
                    label: "Refund",
                    icon: <Undo2 />,
                    danger: true,
                    hidden: o.payment_status !== "paid",
                    onSelect: () => {
                      setRefundAmount(String(o.total))
                      setRefunding(o)
                    },
                  },
                ]}
              />
            ),
          },
        ]}
      />
      <Dialog
        open={!!refunding}
        onClose={() => setRefunding(null)}
        title="Refund order"
        description={refunding ? `Order #${refunding.order_number ?? refunding.id.slice(0, 8)} for ${formatCurrency(refunding.total, refunding.currency)}` : undefined}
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
        <Field label="Refund amount" hint="Leave the full total for a full refund.">
          <Input type="number" min={0} step="0.01" value={refundAmount} onChange={(e) => setRefundAmount(e.target.value)} />
        </Field>
      </Dialog>
    </>
  )
}
