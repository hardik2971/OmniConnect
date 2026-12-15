"use client"

import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { Download, Info } from "lucide-react"
import { toast } from "sonner"
import { StatusBadge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Tabs } from "@/components/ui/tabs"
import { DataTable } from "@/components/shared/data-table"
import { DateRange, rangeToParams, type RangeKey } from "@/components/shared/date-range"
import { PageHeader } from "@/components/shared/page-header"
import { StatCard } from "@/components/shared/stat-card"
import { BillingNav } from "@/components/billing/billing-nav"
import { cycleLabel, planTitle } from "@/components/billing/labels"
import { billingApi, formatMinor, subscriptionsApi, type MetaCharges } from "@/api/billing.api"
import { useList } from "@/hooks/use-list"
import { errorMessage } from "@/lib/http"
import { formatCurrency, formatDate, formatNumber, humanize } from "@/lib/utils"

/** Razorpay's hosted invoice when there is one, otherwise our own HTML invoice. */
async function openInvoice(id: string) {
  // Open the tab synchronously so the browser doesn't treat it as a popup.
  const tab = window.open("about:blank", "_blank")
  try {
    let url: string
    try {
      url = (await subscriptionsApi.invoiceUrl(id)).url
    } catch {
      const blob = await subscriptionsApi.invoiceHtml(id)
      url = URL.createObjectURL(new Blob([blob], { type: "text/html" }))
    }
    if (tab) tab.location.href = url
    else window.open(url, "_blank", "noopener")
  } catch (e) {
    tab?.close()
    toast.error(errorMessage(e))
  }
}

function Payments() {
  const list = useList(["subscription", "payments"], subscriptionsApi.payments)
  const [busy, setBusy] = useState<string | null>(null)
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
        { key: "date", header: "Date", cell: (p) => <span className="font-medium">{formatDate(p.payment_date ?? p.created_at)}</span> },
        { key: "plan", header: "Plan", cell: (p) => (p.plan_name ? `${planTitle(p.plan_name)} ${cycleLabel(p.billing_cycle)}` : "—") },
        { key: "amount", header: "Amount", cell: (p) => <span className="tabular-nums">{formatMinor(p.amount, p.currency || "INR")}</span> },
        {
          key: "status",
          header: "Status",
          cell: (p) => (
            <span className="flex flex-col gap-0.5">
              <StatusBadge status={p.status} />
              {p.failure_reason && <span className="text-xs text-muted">{p.failure_reason}</span>}
            </span>
          ),
        },
        {
          key: "dl",
          header: <span className="sr-only">Invoice</span>,
          className: "text-right",
          cell: (p) =>
            p.status === "paid" ? (
              <Button
                variant="ghost"
                size="sm"
                loading={busy === p.id}
                onClick={async () => {
                  setBusy(p.id)
                  await openInvoice(p.id)
                  setBusy(null)
                }}
              >
                <Download /> Invoice
              </Button>
            ) : null,
        },
      ]}
    />
  )
}

function money(v: number | null | undefined, data?: MetaCharges) {
  if (v === null || v === undefined || !data?.cost_available) return "—"
  return data.currency ? formatCurrency(v, data.currency) : formatNumber(v)
}

function MetaChargesPanel() {
  const [range, setRange] = useState<RangeKey>("30d")
  const r = rangeToParams(range)
  const params = { from_date: r.from, to_date: r.to }
  const q = useQuery({ queryKey: ["billing", "charges", params], queryFn: () => billingApi.charges(params) })
  const d = q.data
  return (
    <>
      <div className="mb-4 flex flex-wrap items-center gap-3">
        <DateRange value={range} onChange={setRange} />
        {d && (
          <span className="text-xs text-muted">
            {formatDate(d.from_date)} – {formatDate(d.to_date)} ({d.timezone})
          </span>
        )}
      </div>
      {d && !d.cost_available && (
        <div className="mb-4 flex items-start gap-2 rounded-[var(--radius-lg)] bg-surface-2 p-3 text-sm text-muted">
          <Info className="mt-0.5 size-4 shrink-0" />
          <p>
            {d.meta_error ? `${d.meta_error}. ` : d.source === "estimate" ? "Your WhatsApp channel isn't connected, so Meta's charges aren't available. " : ""}
            {d.source === "estimate" ? "These volumes are estimated from the messages you sent; costs are billed by Meta directly." : "Meta didn't report costs for this range."}
          </p>
        </div>
      )}
      <div className="mb-6 grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <StatCard label="Total cost" value={d?.totals.cost ?? null} loading={q.isLoading} format={(v) => money(v, d)} />
        <StatCard label="Conversations / messages" value={d?.totals.volume} loading={q.isLoading} tone="accent" />
        <StatCard label="Paid" value={d?.totals.paid_volume} loading={q.isLoading} tone="info" />
        <StatCard label="Free" value={d?.totals.free_volume} loading={q.isLoading} tone="warning" />
      </div>
      <h2 className="mb-3 text-lg font-semibold">By category</h2>
      <DataTable
        className="mb-8"
        rows={d?.by_category ?? []}
        rowKey={(c) => c.category}
        loading={q.isLoading}
        error={q.error}
        onRetry={() => q.refetch()}
        empty={{ title: "No charges in this period" }}
        columns={[
          { key: "category", header: "Category", cell: (c) => <span className="font-medium">{humanize(c.category.toLowerCase())}</span> },
          { key: "volume", header: "Volume", cell: (c) => <span className="tabular-nums">{formatNumber(c.volume)}</span> },
          { key: "paid", header: "Paid", hideOnMobile: true, cell: (c) => <span className="tabular-nums">{formatNumber(c.paid_volume)}</span> },
          { key: "free", header: "Free", hideOnMobile: true, cell: (c) => <span className="tabular-nums">{formatNumber(c.free_volume)}</span> },
          { key: "cost", header: "Cost", cell: (c) => <span className="tabular-nums">{money(c.cost, d)}</span> },
        ]}
      />
      <h2 className="mb-3 text-lg font-semibold">By day</h2>
      <DataTable
        rows={[...(d?.daily ?? [])].reverse()}
        rowKey={(c) => c.date}
        loading={q.isLoading}
        error={q.error}
        onRetry={() => q.refetch()}
        empty={{ title: "No charges in this period" }}
        columns={[
          { key: "date", header: "Date", cell: (c) => <span className="font-medium">{formatDate(c.date)}</span> },
          { key: "volume", header: "Volume", cell: (c) => <span className="tabular-nums">{formatNumber(c.volume)}</span> },
          { key: "paid", header: "Paid", hideOnMobile: true, cell: (c) => <span className="tabular-nums">{formatNumber(c.paid_volume)}</span> },
          { key: "free", header: "Free", hideOnMobile: true, cell: (c) => <span className="tabular-nums">{formatNumber(c.free_volume)}</span> },
          { key: "cost", header: "Cost", cell: (c) => <span className="tabular-nums">{money(c.cost, d)}</span> },
        ]}
      />
    </>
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
          { value: "charges", label: "WhatsApp (Meta) charges" },
        ]}
      />
      {tab === "payments" ? <Payments /> : <MetaChargesPanel />}
    </>
  )
}
