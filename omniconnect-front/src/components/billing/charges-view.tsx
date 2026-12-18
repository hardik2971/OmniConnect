"use client"

import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { Download, ExternalLink, Eye, Info, Mail } from "lucide-react"
import { toast } from "sonner"
import { StatusBadge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Select } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { Tabs } from "@/components/ui/tabs"
import { DataTable } from "@/components/shared/data-table"
import { DateRange, rangeToParams, type RangeKey } from "@/components/shared/date-range"
import { PageHeader } from "@/components/shared/page-header"
import { StatCard } from "@/components/shared/stat-card"
import { BillingNav } from "@/components/billing/billing-nav"
import { cycleLabel, planTitle } from "@/components/billing/labels"
import { billingApi, formatMinor, subscriptionsApi, type MetaCharges, type SubscriptionPaymentRow } from "@/api/billing.api"
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import { errorMessage } from "@/lib/http"
import { translate, useT } from "@/lib/i18n"
import { formatCurrency, formatDate, formatNumber, humanize } from "@/lib/utils"

/** Saves our invoice as a PDF file (built by the API, the same for every payment provider). */
async function downloadInvoicePdf(id: string, name: string) {
  try {
    const blob = await subscriptionsApi.invoicePdf(id)
    const url = URL.createObjectURL(new Blob([blob], { type: "application/pdf" }))
    const a = document.createElement("a")
    a.href = url
    a.download = `${name}.pdf`
    document.body.appendChild(a)
    a.click()
    a.remove()
    setTimeout(() => URL.revokeObjectURL(url), 10_000)
  } catch (e) {
    toast.error(translate(errorMessage(e)))
  }
}

/** Razorpay's own hosted invoice, when the payment has one. */
function useGatewayInvoice(payment: SubscriptionPaymentRow | null) {
  return useQuery({
    queryKey: ["subscription", "invoice-url", payment?.id],
    queryFn: () => subscriptionsApi.invoiceUrl(payment!.id),
    enabled: !!payment && (!payment.provider || payment.provider === "razorpay"),
    retry: false,
    staleTime: 5 * 60_000,
  })
}

/** Invoice details in a dialog: who it's billed to, the line, totals, and resend / download. */
function InvoiceDialog({ payment, onClose, onResend, resending }: { payment: SubscriptionPaymentRow | null; onClose: () => void; onResend: (id: string) => void; resending: boolean }) {
  const q = useQuery({ queryKey: ["subscription", "invoice", payment?.id], queryFn: () => subscriptionsApi.invoice(payment!.id), enabled: !!payment })
  const gatewayUrl = useGatewayInvoice(payment).data?.url
  const t = useT()
  const [saving, setSaving] = useState(false)
  const d = q.data
  const money = (v: number) => (d ? formatCurrency(v, d.currency) : "—")
  return (
    <Dialog
      open={!!payment}
      onClose={onClose}
      title={d?.invoice_number ?? "Invoice"}
      description={d ? t("Issued on {date}", { date: formatDate(d.invoice_date) }) : undefined}
      size="lg"
      footer={
        payment && (
          <>
            <Button variant="outline" loading={resending} onClick={() => onResend(payment.id)}>
              <Mail /> Resend email
            </Button>
            {gatewayUrl && (
              <Button variant="outline" onClick={() => window.open(gatewayUrl, "_blank", "noopener")}>
                <ExternalLink /> {t("Razorpay invoice")}
              </Button>
            )}
            <Button
              loading={saving}
              onClick={async () => {
                setSaving(true)
                await downloadInvoicePdf(payment.id, d?.invoice_number ?? `invoice-${payment.id.slice(0, 8)}`)
                setSaving(false)
              }}
            >
              <Download /> {t("Download PDF")}
            </Button>
          </>
        )
      }
    >
      {q.isLoading ? (
        <Skeleton className="h-48" />
      ) : q.error ? (
        <p className="text-sm text-danger">{t(errorMessage(q.error))}</p>
      ) : d ? (
        <div className="space-y-4 text-sm">
          <div className="rounded-xl border border-border bg-surface-2 p-4">
            <p className="mb-1 text-xs text-muted">{t("Billed to")}</p>
            <p className="font-medium">{d.customer.name}</p>
            {d.customer.email && <p className="text-muted">{d.customer.email}</p>}
            {d.customer.phone && <p className="text-muted">{d.customer.phone}</p>}
            <p className="text-muted">{[...d.customer.address_lines, [d.customer.city, d.customer.zip].filter(Boolean).join(" "), d.customer.state, d.customer.country].filter(Boolean).join(", ")}</p>
            {d.customer.gstin && <p className="mt-1">{t("Tax ID: {id}", { id: d.customer.gstin })}</p>}
          </div>
          <table className="w-full">
            <thead className="text-left text-xs text-muted">
              <tr>
                <th className="pb-2 font-medium">{t("Description")}</th>
                <th className="pb-2 text-right font-medium">{t("Qty")}</th>
                <th className="pb-2 text-right font-medium">{t("Amount")}</th>
              </tr>
            </thead>
            <tbody>
              {d.items.map((i) => (
                <tr key={i.description} className="border-t border-border">
                  <td className="py-2">{i.description}</td>
                  <td className="py-2 text-right tabular-nums">{i.quantity}</td>
                  <td className="py-2 text-right tabular-nums">{money(i.amount)}</td>
                </tr>
              ))}
            </tbody>
          </table>
          <dl className="space-y-1 rounded-xl border border-border p-4 tabular-nums">
            <div className="flex justify-between">
              <dt className="text-muted">{t("Subtotal")}</dt>
              <dd>{money(d.totals.sub_total)}</dd>
            </div>
            {d.totals.gst_applicable && (
              <div className="flex justify-between">
                <dt className="text-muted">{t("GST ({rate}%)", { rate: d.totals.gst_rate })}</dt>
                <dd>{money(d.totals.gst_total)}</dd>
              </div>
            )}
            <div className="flex justify-between border-t border-border pt-2 font-display text-base font-semibold">
              <dt>{t("Total")}</dt>
              <dd>{money(d.totals.total)}</dd>
            </div>
          </dl>
        </div>
      ) : null}
    </Dialog>
  )
}

function Payments() {
  const [status, setStatus] = useState("")
  const list = useList(["subscription", "payments"], subscriptionsApi.payments, { filters: { status: (status || undefined) as "paid" | "failed" | "refunded" | undefined } })
  const [busy, setBusy] = useState<string | null>(null)
  const [viewing, setViewing] = useState<SubscriptionPaymentRow | null>(null)
  const t = useT()
  const resend = useMutate((id: string) => subscriptionsApi.emailInvoice(id), { success: (r) => t("Invoice sent to {email}", { email: r.sent_to }) })
  return (
    <>
      <DataTable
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
        searchPlaceholder="Search by invoice number or plan"
        toolbar={
          <Select aria-label={t("Status")} value={status} onChange={(e) => setStatus(e.target.value)} className="h-9 w-36">
            <option value="">All statuses</option>
            <option value="paid">Paid</option>
            <option value="failed">Failed</option>
            <option value="refunded">Refunded</option>
          </Select>
        }
        onRowClick={(p) => (p.status === "paid" ? setViewing(p) : undefined)}
        empty={
          list.search || status
            ? { title: "No matching payments", description: "Try another invoice number or status." }
            : { title: "No payments yet", description: "Subscription payments and invoices will be listed here." }
        }
        columns={[
          { key: "date", header: "Date", cell: (p) => <span className="font-medium">{formatDate(p.payment_date ?? p.created_at)}</span> },
          { key: "plan", header: "Plan", cell: (p) => (p.plan_name ? `${planTitle(p.plan_name)} ${t(cycleLabel(p.billing_cycle))}` : "—") },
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
            header: <span className="sr-only">{t("Invoice")}</span>,
            className: "text-right",
            cell: (p) =>
              p.status === "paid" ? (
                <span className="inline-flex gap-1" onClick={(e) => e.stopPropagation()}>
                  <Button variant="ghost" size="sm" onClick={() => setViewing(p)}>
                    <Eye /> View
                  </Button>
                  <Button
                    variant="ghost"
                    size="sm"
                    loading={busy === p.id}
                    title={t("Download the invoice as a PDF")}
                    onClick={async () => {
                      setBusy(p.id)
                      await downloadInvoicePdf(p.id, `invoice-${(p.payment_date ?? p.created_at).slice(0, 10)}`)
                      setBusy(null)
                    }}
                  >
                    <Download /> {t("PDF")}
                  </Button>
                  <Button variant="ghost" size="sm" aria-label="Email invoice" title={t("Email invoice")} loading={resend.isPending && resend.variables === p.id} onClick={() => resend.mutate(p.id)}>
                    <Mail />
                  </Button>
                </span>
              ) : null,
          },
        ]}
      />
      <InvoiceDialog payment={viewing} onClose={() => setViewing(null)} onResend={(id) => resend.mutate(id)} resending={resend.isPending} />
    </>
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
  const t = useT()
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
            {d.meta_error ? `${d.meta_error}. ` : d.source === "estimate" ? t("Your WhatsApp channel isn't connected, so Meta's charges aren't available.") + " " : ""}
            {d.source === "estimate" ? t("These volumes are estimated from the messages you sent; costs are billed by Meta directly.") : t("Meta didn't report costs for this range.")}
          </p>
        </div>
      )}
      <div className="mb-6 grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <StatCard label="Total cost" value={d?.totals.cost ?? null} loading={q.isLoading} format={(v) => money(v, d)} />
        <StatCard label="Conversations / messages" value={d?.totals.volume} loading={q.isLoading} tone="accent" />
        <StatCard label="Paid" value={d?.totals.paid_volume} loading={q.isLoading} tone="info" />
        <StatCard label="Free" value={d?.totals.free_volume} loading={q.isLoading} tone="warning" />
      </div>
      <h2 className="mb-3 text-lg font-semibold">{t("By category")}</h2>
      <DataTable
        className="mb-8"
        rows={d?.by_category ?? []}
        rowKey={(c) => c.category}
        loading={q.isLoading}
        error={q.error}
        onRetry={() => q.refetch()}
        empty={{ title: "No charges in this period" }}
        columns={[
          { key: "category", header: "Category", cell: (c) => <span className="font-medium">{t(humanize(c.category.toLowerCase()))}</span> },
          { key: "volume", header: "Volume", cell: (c) => <span className="tabular-nums">{formatNumber(c.volume)}</span> },
          { key: "paid", header: "Paid", hideOnMobile: true, cell: (c) => <span className="tabular-nums">{formatNumber(c.paid_volume)}</span> },
          { key: "free", header: "Free", hideOnMobile: true, cell: (c) => <span className="tabular-nums">{formatNumber(c.free_volume)}</span> },
          { key: "cost", header: "Cost", cell: (c) => <span className="tabular-nums">{money(c.cost, d)}</span> },
        ]}
      />
      <h2 className="mb-3 text-lg font-semibold">{t("By day")}</h2>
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
