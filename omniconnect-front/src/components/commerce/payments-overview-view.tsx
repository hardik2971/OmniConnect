"use client"

import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { CircleCheck, Link2, Plug, QrCode, RefreshCw, Unplug, Wallet } from "lucide-react"
import { Badge, StatusBadge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Field, Input, Select } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { CopyButton } from "@/components/shared/copy-button"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { StatCard } from "@/components/shared/stat-card"
import { ErrorState } from "@/components/shared/states"
import { confirm } from "@/components/shared/confirm"
import { CommerceNav } from "@/components/commerce/commerce-nav"
import { PaymentsToolbar, PROVIDERS, providerCurrency, usePaymentConnection, useProvider } from "@/components/commerce/payments-shared"
import { paymentConnectionApi, paymentsApi, type PaymentConnectBody, type PaymentProvider } from "@/api/commerce.api"
import { useMutate } from "@/hooks/use-mutate"
import { cn, formatCurrency, formatDate, humanize, timeAgo } from "@/lib/utils"
import { useT } from "@/lib/i18n"

/** Creem connect options (`CreemConstants::CURRENCIES / TAX_MODES / TAX_CATEGORIES`). */
const CREEM_CURRENCIES = ["USD", "EUR"]
const CREEM_TAX_MODES = [
  { value: "inclusive", label: "Prices include tax", hint: "The customer pays exactly the amount you request." },
  { value: "exclusive", label: "Tax is added on top", hint: "Creem adds the customer's sales tax at checkout." },
]
const CREEM_TAX_CATEGORIES = [
  { value: "digital-goods-service", label: "Digital goods or services" },
  { value: "saas", label: "Software (SaaS)" },
  { value: "ebooks", label: "E-books" },
]

const CREDENTIALS: Record<PaymentProvider, { name: string; label: string; secret?: boolean; placeholder?: string }[]> = {
  razorpay: [
    { name: "key_id", label: "Key ID", placeholder: "rzp_live_…" },
    { name: "key_secret", label: "Key secret", secret: true },
    { name: "webhook_secret", label: "Webhook secret", secret: true },
  ],
  creem: [
    { name: "api_key", label: "API key", secret: true, placeholder: "creem_…" },
    { name: "webhook_secret", label: "Webhook secret", secret: true },
  ],
}

const CREEM_DEFAULTS = { currency: "USD", tax_mode: "inclusive", tax_categories: ["digital-goods-service"] }

function ConnectForm({ provider, label }: { provider: PaymentProvider; label: string }) {
  const t = useT()
  const api = paymentConnectionApi(provider)
  const key = ["payment-connection", provider]
  const setup = useQuery({ queryKey: [...key, "setup"], queryFn: api.setup })
  const [creds, setCreds] = useState<Record<string, string>>({})
  const [creem, setCreem] = useState(CREEM_DEFAULTS)
  const connect = useMutate((body: PaymentConnectBody) => api.connect(body), {
    success: t("{name} connected", { name: label }),
    invalidate: [key, ["payments", provider]],
    onSuccess: () => {
      setCreds({})
      setCreem(CREEM_DEFAULTS)
    },
  })
  const webhookUrl = setup.data?.webhook_url ?? null
  const events = Array.isArray(setup.data?.webhook_events) ? setup.data.webhook_events : []
  const filled = CREDENTIALS[provider].every((c) => (creds[c.name] ?? "").trim())
  const ready = filled && (provider === "razorpay" || creem.tax_categories.length > 0)

  return (
    <form
      className="space-y-4"
      onSubmit={(e) => {
        e.preventDefault()
        if (!ready) return
        const body: PaymentConnectBody = Object.fromEntries(CREDENTIALS[provider].map((c) => [c.name, (creds[c.name] ?? "").trim()]))
        connect.mutate(provider === "creem" ? { ...body, ...creem } : body)
      }}
    >
      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
        {CREDENTIALS[provider].map((c) => (
          <Field key={c.name} label={c.label} htmlFor={`cred-${provider}-${c.name}`} required>
            <Input
              id={`cred-${provider}-${c.name}`}
              type={c.secret ? "password" : "text"}
              autoComplete="off"
              placeholder={c.placeholder}
              value={creds[c.name] ?? ""}
              onChange={(e) => setCreds((s) => ({ ...s, [c.name]: e.target.value }))}
            />
          </Field>
        ))}
        {provider === "creem" && (
          <>
            <Field label="Currency" htmlFor="creem-currency" hint="Creem settles in US dollars or euros.">
              <Select id="creem-currency" value={creem.currency} onChange={(e) => setCreem((s) => ({ ...s, currency: e.target.value }))}>
                {CREEM_CURRENCIES.map((c) => (
                  <option key={c} value={c}>
                    {c}
                  </option>
                ))}
              </Select>
            </Field>
            <Field label="Tax" htmlFor="creem-tax-mode" hint={CREEM_TAX_MODES.find((m) => m.value === creem.tax_mode)?.hint}>
              <Select id="creem-tax-mode" value={creem.tax_mode} onChange={(e) => setCreem((s) => ({ ...s, tax_mode: e.target.value }))}>
                {CREEM_TAX_MODES.map((m) => (
                  <option key={m.value} value={m.value}>
                    {m.label}
                  </option>
                ))}
              </Select>
            </Field>
            <Field label="What you sell" required className="sm:col-span-2" hint="Creem uses this to apply the right tax. Pick everything you sell.">
              <div className="flex flex-wrap gap-1.5">
                {CREEM_TAX_CATEGORIES.map((c) => {
                  const on = creem.tax_categories.includes(c.value)
                  return (
                    <button
                      type="button"
                      key={c.value}
                      aria-pressed={on}
                      onClick={() =>
                        setCreem((s) => ({ ...s, tax_categories: on ? s.tax_categories.filter((x) => x !== c.value) : [...s.tax_categories, c.value] }))
                      }
                      className={cn(
                        "rounded-lg border px-2.5 py-1 text-[13px] transition-colors",
                        on ? "border-primary bg-primary-soft text-primary-strong" : "border-border text-muted hover:text-fg",
                      )}
                    >
                      {t(c.label)}
                    </button>
                  )
                })}
              </div>
            </Field>
          </>
        )}
      </div>
      {setup.isLoading ? (
        <Skeleton className="h-14" />
      ) : webhookUrl ? (
        <div className="space-y-2 rounded-xl bg-surface-2/60 p-3">
          <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
            <div className="min-w-0 flex-1">
              <p className="text-[13px] font-medium">{t("Webhook URL")}</p>
              <p className="truncate font-mono text-xs text-muted">{webhookUrl}</p>
            </div>
            <CopyButton value={webhookUrl} />
          </div>
          {events.length > 0 && (
            <p className="text-xs text-muted">
              {t("In your {provider} dashboard, add this URL as a webhook with these events: {events}. Paste its secret above.", { provider: label, events: events.join(", ") })}
            </p>
          )}
        </div>
      ) : null}
      <div className="flex justify-end">
        <Button type="submit" loading={connect.isPending} disabled={!ready}>
          <Plug /> {t("Connect {name}", { name: label })}
        </Button>
      </div>
    </form>
  )
}

function ConnectionCard({ provider }: { provider: PaymentProvider }) {
  const t = useT()
  const api = paymentConnectionApi(provider)
  const key = ["payment-connection", provider]
  const status = usePaymentConnection(provider)
  const label = PROVIDERS.find((p) => p.value === provider)!.label
  const recheck = useMutate(() => api.recheck(), { success: "Connection checked", invalidate: [key] })
  const disconnect = useMutate(() => api.disconnect(), { success: t("{name} disconnected", { name: label }), invalidate: [key, ["payments", provider]] })
  const s = status.data

  return (
    <Card className="mb-6">
      <CardHeader
        title={t("{provider} connection", { provider: label })}
        description={t("Payments you request in chats are collected through your own {provider} account.", { provider: label })}
        action={s ? <StatusBadge status={s.connected ? "connected" : "disconnected"} /> : undefined}
      />
      <CardBody>
        {status.isLoading ? (
          <Skeleton className="h-12" />
        ) : status.error ? (
          <ErrorState error={status.error} onRetry={() => status.refetch()} />
        ) : s?.connected ? (
          <div className="space-y-3">
            <div className="flex flex-col gap-3 sm:flex-row sm:items-center">
              <span className="flex size-10 items-center justify-center rounded-xl bg-success-soft text-success">
                <CircleCheck className="size-5" />
              </span>
              <div className="flex-1 text-sm">
                <p className="font-medium">
                  {s.key_id_masked ?? s.api_key_masked ?? t("{provider} account", { provider: label })}
                  {s.mode && <Badge className="ml-2">{t("{mode} mode", { mode: t(humanize(s.mode)) })}</Badge>}
                </p>
                <p className="text-muted">
                  {s.connected_at ? t("Connected {date}", { date: formatDate(s.connected_at) }) : t("Connected")}
                  {provider === "creem" && s.currency ? ` · ${t("collects in {currency}", { currency: s.currency })}` : ""}
                  {s.last_webhook_at ? ` · ${t("last payment event {time}", { time: timeAgo(s.last_webhook_at) })}` : ""}
                </p>
              </div>
              <div className="flex gap-2">
                <Button variant="outline" size="sm" loading={recheck.isPending} onClick={() => recheck.mutate()}>
                  <RefreshCw /> Check connection
                </Button>
                <Button
                  variant="outline"
                  size="sm"
                  loading={disconnect.isPending}
                  onClick={async () => {
                    if (await confirm({ title: t("Disconnect {name}?", { name: label }), description: "Open payment links and QR codes stop accepting payments.", danger: true, confirmLabel: "Disconnect" }))
                      disconnect.mutate()
                  }}
                >
                  <Unplug /> Disconnect
                </Button>
              </div>
            </div>
            {s.last_webhook_error && <p className="rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{t("Last webhook problem:")} {s.last_webhook_error}</p>}
            {provider === "razorpay" && s.qr_codes_enabled === false && (
              <p className="rounded-lg bg-warning-soft px-3 py-2 text-sm text-warning">{t("QR codes are not enabled on this Razorpay account. Payment links still work.")}</p>
            )}
          </div>
        ) : (
          <ConnectForm provider={provider} label={label} />
        )}
      </CardBody>
    </Card>
  )
}

export function PaymentsOverviewView() {
  const t = useT()
  const provider = useProvider()
  const api = paymentsApi(provider)
  const connection = usePaymentConnection(provider)
  const summary = useQuery({ queryKey: ["payments", provider, "summary"], queryFn: api.summary })
  const recent = useQuery({ queryKey: ["payments", provider, "requests", "recent"], queryFn: () => api.requests({ per_page: 5 }) })
  const cur = providerCurrency(provider, summary.data?.currency ?? connection.data?.currency)
  const d = summary.data
  const minor = (paise?: number, cents?: number) => (provider === "razorpay" ? paise : cents)
  const toMajor = (v?: number) => (typeof v === "number" ? v / 100 : undefined)
  const money = (n: number) => formatCurrency(n, cur)

  return (
    <>
      <PageHeader title="Payments" description="Collect payments with links and QR codes you send in WhatsApp." />
      <CommerceNav />
      <PaymentsToolbar />
      <ConnectionCard provider={provider} />
      <div className="mb-6 grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <StatCard label="Collected today" value={toMajor(minor(d?.collected_today_paise, d?.collected_today_cents))} format={money} loading={summary.isLoading} icon={<Wallet />} />
        <StatCard label="Collected, last 30 days" value={toMajor(minor(d?.collected_30d_paise, d?.collected_30d_cents))} format={money} loading={summary.isLoading} tone="accent" />
        <StatCard label="Payments, last 30 days" value={d?.payments_30d} loading={summary.isLoading} tone="info" />
        <StatCard
          label="Open links and QR codes"
          value={d ? d.active_links + d.active_qr_codes : undefined}
          hint={d ? t("{links} links · {qr} QR codes", { links: d.active_links, qr: d.active_qr_codes }) : undefined}
          loading={summary.isLoading}
          tone="warning"
        />
      </div>
      {summary.error && <ErrorState error={summary.error} onRetry={() => summary.refetch()} />}
      <h2 className="mb-3 text-lg font-semibold">{t("Latest payment requests")}</h2>
      <DataTable
        rows={recent.data?.items ?? []}
        rowKey={(r) => r.id}
        loading={recent.isLoading}
        error={recent.error}
        onRetry={() => recent.refetch()}
        empty={{ title: "No payment requests yet", description: "Create a payment link or QR code to start collecting." }}
        columns={[
          {
            key: "desc",
            header: "Description",
            cell: (r) => (
              <span className="flex items-center gap-2 font-medium">
                {r.kind === "qr_code" ? <QrCode className="size-4 text-muted" /> : <Link2 className="size-4 text-muted" />}
                {r.description ?? r.name ?? t("Payment")}
              </span>
            ),
          },
          { key: "customer", header: "Customer", cell: (r) => r.contact?.name ?? <span className="text-muted">{t("Anyone with the link")}</span> },
          {
            key: "amount",
            header: "Amount",
            cell: (r) => <span className="tabular-nums">{r.amount === null ? t("Customer chooses") : formatCurrency(r.amount, (r.currency || cur).toUpperCase())}</span>,
          },
          { key: "status", header: "Status", cell: (r) => <StatusBadge status={r.status} /> },
          { key: "created", header: "Created", hideOnMobile: true, cell: (r) => <span className="text-muted">{formatDate(r.created_at, true)}</span> },
        ]}
      />
    </>
  )
}
