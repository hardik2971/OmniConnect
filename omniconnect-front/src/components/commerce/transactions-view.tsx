"use client"

import { Undo2 } from "lucide-react"
import { Badge, StatusBadge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { confirm } from "@/components/shared/confirm"
import { CommerceNav } from "@/components/commerce/commerce-nav"
import { PaymentsToolbar, useProvider } from "@/components/commerce/payments-shared"
import { paymentsApi } from "@/api/commerce.api"
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import { formatCurrency, formatDate, humanize } from "@/lib/utils"
import type { PaymentTransaction } from "@/types/models"

export function TransactionsView() {
  const provider = useProvider()
  const api = paymentsApi(provider)
  const list = useList<PaymentTransaction>(["payments", provider, "transactions"], (p) => api.transactions(p))
  const refund = useMutate((id: string) => api.refund(id), { success: "Refund issued", invalidate: [["payments", provider]] })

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
        searchPlaceholder="Search by payment ID or customer"
        empty={{ title: "No transactions yet", description: "Payments appear here as soon as customers pay." }}
        columns={[
          {
            key: "payment",
            header: "Payment",
            cell: (t) => (
              <div>
                <p className="font-mono text-xs">{t.payment_id ?? t.id}</p>
                <p className="text-xs text-muted">{formatDate(t.created_at, true)}</p>
              </div>
            ),
          },
          { key: "customer", header: "Customer", cell: (t) => t.contact?.name ?? <span className="text-muted">Unknown</span> },
          { key: "method", header: "Method", hideOnMobile: true, cell: (t) => (t.method ? <Badge>{humanize(t.method)}</Badge> : "—") },
          { key: "amount", header: "Amount", cell: (t) => <span className="font-medium tabular-nums">{formatCurrency(t.amount, t.currency)}</span> },
          { key: "status", header: "Status", cell: (t) => <StatusBadge status={t.status} /> },
          {
            key: "refund",
            header: <span className="sr-only">Refund</span>,
            className: "text-right",
            cell: (t) =>
              ["captured", "paid", "success", "completed"].includes(t.status.toLowerCase()) ? (
                <Button
                  variant="ghost"
                  size="sm"
                  onClick={async () => {
                    if (await confirm({ title: `Refund ${formatCurrency(t.amount, t.currency)}?`, description: "The full amount goes back to the customer.", danger: true, confirmLabel: "Refund" }))
                      refund.mutate(t.id)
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
