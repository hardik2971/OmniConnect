"use client"

import { useState } from "react"
import { Undo2 } from "lucide-react"
import { Badge, StatusBadge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Select } from "@/components/ui/input"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { confirm } from "@/components/shared/confirm"
import { CommerceNav } from "@/components/commerce/commerce-nav"
import { PaymentsToolbar, providerCurrency, usePaymentConnection, useProvider } from "@/components/commerce/payments-shared"
import { paymentsApi } from "@/api/commerce.api"
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import { formatCurrency, formatDate, humanize } from "@/lib/utils"
import { useT } from "@/lib/i18n"
import type { PaymentTransaction } from "@/types/models"

const STATUSES = ["captured", "partially_refunded", "refunded", "disputed"]

export function TransactionsView() {
  const tr = useT()
  const provider = useProvider()
  const api = paymentsApi(provider)
  const connection = usePaymentConnection(provider)
  const cur = providerCurrency(provider, connection.data?.currency)
  const [status, setStatus] = useState("")
  const list = useList<PaymentTransaction>(["payments", provider, "transactions"], (p) => api.transactions(p), { filters: { status: status || undefined } })
  const refund = useMutate((id: string) => api.refund(id), { success: "Refund issued", invalidate: [["payments", provider], ["orders"]] })

  /** Provider payment id (what refunds are keyed on) and the amount in major units. */
  const paymentId = (t: PaymentTransaction) => (provider === "razorpay" ? t.razorpay_payment_id : t.creem_transaction_id) ?? t.id
  const amount = (t: PaymentTransaction) => ((provider === "razorpay" ? t.amount_paise : t.amount_cents) ?? 0) / 100
  const money = (t: PaymentTransaction) => formatCurrency(amount(t), (t.currency || cur).toUpperCase())
  const request = (t: PaymentTransaction) => t.payment_request ?? t.creem_payment_request ?? null

  return (
    <>
      <PageHeader title="Transactions" description="Every payment collected through your connected account." />
      <CommerceNav />
      <PaymentsToolbar />
      <DataTable<PaymentTransaction>
        rows={list.items}
        rowKey={(r) => r.id}
        loading={list.isLoading}
        fetching={list.isFetching}
        error={list.error}
        onRetry={() => list.refetch()}
        pagination={list.pagination}
        onPageChange={list.setPage}
        search={list.search}
        onSearch={list.setSearch}
        searchPlaceholder="Search by payment ID, payer or customer"
        toolbar={
          <Select aria-label={tr("Status")} value={status} onChange={(e) => { setStatus(e.target.value); list.setPage(1) }} className="h-9 w-44">
            <option value="">All statuses</option>
            {STATUSES.map((s) => <option key={s} value={s}>{humanize(s)}</option>)}
          </Select>
        }
        empty={{ title: "No transactions yet", description: "Payments appear here as soon as customers pay." }}
        columns={[
          {
            key: "payment",
            header: "Payment",
            cell: (t) => (
              <div>
                <p className="font-mono text-xs">{paymentId(t)}</p>
                <p className="text-xs text-muted">{formatDate(t.created_at, true)}</p>
              </div>
            ),
          },
          {
            key: "for",
            header: "For",
            hideOnMobile: true,
            cell: (t) => <span className="text-muted">{request(t)?.description ?? "—"}</span>,
          },
          {
            key: "customer",
            header: "Customer",
            cell: (t) => t.contact?.name ?? t.payer_name ?? t.payer_email ?? t.vpa ?? <span className="text-muted">{tr("Unknown")}</span>,
          },
          { key: "method", header: "Method", hideOnMobile: true, cell: (t) => (t.method ? <Badge>{humanize(t.method)}</Badge> : "—") },
          { key: "amount", header: "Amount", cell: (t) => <span className="font-medium tabular-nums">{money(t)}</span> },
          { key: "status", header: "Status", cell: (t) => <StatusBadge status={t.status} /> },
          {
            key: "refund",
            header: <span className="sr-only">{tr("Refund")}</span>,
            className: "text-right",
            cell: (t) =>
              t.status === "captured" || (provider === "razorpay" && t.status === "partially_refunded") ? (
                <Button
                  variant="ghost"
                  size="sm"
                  loading={refund.isPending && refund.variables === paymentId(t)}
                  onClick={async () => {
                    if (
                      await confirm({
                        title: tr("Refund {amount}?", { amount: money(t) }),
                        description: "The remaining amount goes back to the customer's original payment method.",
                        danger: true,
                        confirmLabel: "Refund",
                      })
                    )
                      refund.mutate(paymentId(t))
                  }}
                >
                  <Undo2 /> Refund
                </Button>
              ) : null,
          },
        ]}
      />
    </>
  )
}
