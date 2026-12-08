"use client"

import { useState } from "react"
import { Download } from "lucide-react"
import { toast } from "sonner"
import { StatusBadge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Tabs } from "@/components/ui/tabs"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { BillingNav } from "@/components/billing/billing-nav"
import { billingApi, subscriptionsApi } from "@/api/billing.api"
import { useList } from "@/hooks/use-list"
import { errorMessage } from "@/lib/http"
import { formatCurrency, formatDate, humanize } from "@/lib/utils"

function Payments() {
  const list = useList(["subscription", "payments"], subscriptionsApi.payments)
  const [busy, setBusy] = useState<string | null>(null)
  const invoice = async (id: string) => {
    setBusy(id)
    try {
      const { url } = await subscriptionsApi.invoiceUrl(id)
      window.open(url, "_blank", "noopener")
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setBusy(null)
    }
  }
  return (
    <DataTable
      rows={list.items}
      rowKey={(r) => r.id}
      loading={list.isLoading}
      fetching={list.isFetching}
      error={list.error}
      onRetry={() => list.refetch()}
      pagination={list.pagination}
      onPageChange={list.setPage}
      empty={{ title: "No payments yet", description: "Subscription payments and invoices will be listed here." }}
      columns={[
        { key: "invoice", header: "Invoice", cell: (p) => <span className="font-medium">{p.invoice_number ?? p.id.slice(0, 8)}</span> },
        { key: "plan", header: "Plan", cell: (p) => p.plan_name ?? "—" },
        { key: "amount", header: "Amount", cell: (p) => <span className="tabular-nums">{formatCurrency(p.amount, p.currency ?? "USD")}</span> },
        { key: "status", header: "Status", cell: (p) => <StatusBadge status={p.status} /> },
        { key: "date", header: "Date", hideOnMobile: true, cell: (p) => <span className="text-muted">{formatDate(p.paid_at ?? p.created_at)}</span> },
        {
          key: "dl",
          header: <span className="sr-only">Invoice</span>,
          className: "text-right",
          cell: (p) => (
            <Button variant="ghost" size="sm" loading={busy === p.id} onClick={() => invoice(p.id)}>
              <Download /> Invoice
            </Button>
          ),
        },
      ]}
    />
  )
}

function Charges() {
  const list = useList(["billing", "charges"], billingApi.charges)
  return (
    <DataTable
      rows={list.items}
      rowKey={(r) => r.id}
      loading={list.isLoading}
      fetching={list.isFetching}
      error={list.error}
      onRetry={() => list.refetch()}
      pagination={list.pagination}
      onPageChange={list.setPage}
      empty={{ title: "No usage charges", description: "Conversation and add-on charges beyond your plan appear here." }}
      columns={[
        { key: "description", header: "Description", cell: (c) => <span className="font-medium">{c.description ?? humanize(c.type ?? "charge")}</span> },
        { key: "type", header: "Type", hideOnMobile: true, cell: (c) => humanize(c.type ?? "") },
        { key: "amount", header: "Amount", cell: (c) => <span className="tabular-nums">{formatCurrency(c.amount, c.currency ?? "USD")}</span> },
        { key: "status", header: "Status", cell: (c) => <StatusBadge status={c.status ?? "pending"} /> },
        { key: "date", header: "Date", cell: (c) => <span className="text-muted">{formatDate(c.created_at)}</span> },
      ]}
    />
  )
}

export function ChargesView() {
  const [tab, setTab] = useState<"payments" | "charges">("payments")
  return (
    <>
      <PageHeader title="Billing" description="Every payment and charge on your account." />
      <BillingNav />
      <Tabs<"payments" | "charges">
        className="mb-4"
        size="sm"
        value={tab}
        onChange={setTab}
        items={[
          { value: "payments", label: "Payments & invoices" },
          { value: "charges", label: "Usage charges" },
        ]}
      />
      {tab === "payments" ? <Payments /> : <Charges />}
    </>
  )
}
