"use client"

import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { CircleCheck, Plug, RefreshCw, Unplug, Wallet } from "lucide-react"
import { StatusBadge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Field, Input } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { CopyButton } from "@/components/shared/copy-button"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { StatCard } from "@/components/shared/stat-card"
import { ErrorState } from "@/components/shared/states"
import { confirm } from "@/components/shared/confirm"
import { CommerceNav } from "@/components/commerce/commerce-nav"
import { PaymentsToolbar, PROVIDERS, useProvider } from "@/components/commerce/payments-shared"
import { paymentConnectionApi, paymentsApi, type PaymentProvider } from "@/api/commerce.api"
import { useMutate } from "@/hooks/use-mutate"
import { formatCurrency, formatDate } from "@/lib/utils"

const CREDENTIALS: Record<PaymentProvider, { name: string; label: string; secret?: boolean }[]> = {
  razorpay: [
    { name: "key_id", label: "Key ID" },
    { name: "key_secret", label: "Key secret", secret: true },
    { name: "webhook_secret", label: "Webhook secret", secret: true },
  ],
  creem: [
    { name: "api_key", label: "API key", secret: true },
    { name: "webhook_secret", label: "Webhook secret", secret: true },
  ],
}

function ConnectionCard({ provider }: { provider: PaymentProvider }) {
  const api = paymentConnectionApi(provider)
  const key = ["payment-connection", provider]
  const status = useQuery({ queryKey: key, queryFn: api.status })
  const setup = useQuery({ queryKey: [...key, "setup"], queryFn: api.setup, enabled: status.data?.connected === false })
  const [creds, setCreds] = useState<Record<string, string>>({})
  const label = PROVIDERS.find((p) => p.value === provider)!.label
  const connect = useMutate(() => api.connect(creds), { success: `${label} connected`, invalidate: [key, ["payments"]], onSuccess: () => setCreds({}) })
  const recheck = useMutate(() => api.recheck(), { success: "Connection checked", invalidate: [key] })
  const disconnect = useMutate(() => api.disconnect(), { success: `${label} disconnected`, invalidate: [key] })
  const webhookUrl = typeof setup.data?.webhook_url === "string" ? setup.data.webhook_url : null

  return (
    <Card className="mb-6">
      <CardHeader
        title={`${label} connection`}
        description={`Payments you request in chats are collected through your own ${label} account.`}
        action={status.data ? <StatusBadge status={status.data.connected ? "connected" : "disconnected"} /> : undefined}
      />
      <CardBody>
        {status.isLoading ? (
          <Skeleton className="h-12" />
        ) : status.error ? (
          <ErrorState error={status.error} onRetry={() => status.refetch()} />
        ) : status.data?.connected ? (
          <div className="flex flex-col gap-3 sm:flex-row sm:items-center">
            <span className="flex size-10 items-center justify-center rounded-xl bg-success-soft text-success">
              <CircleCheck className="size-5" />
            </span>
            <div className="flex-1 text-sm">
              <p className="font-medium">{status.data.account ?? status.data.email ?? `${label} account`}</p>
              {status.data.connected_at && <p className="text-muted">Connected {formatDate(status.data.connected_at)}</p>}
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
                  if (await confirm({ title: `Disconnect ${label}?`, description: "Open payment links stop accepting payments.", danger: true, confirmLabel: "Disconnect" }))
                    disconnect.mutate()
                }}
              >
                <Unplug /> Disconnect
              </Button>
            </div>
          </div>
        ) : (
          <form
            className="space-y-4"
            onSubmit={(e) => {
              e.preventDefault()
              connect.mutate()
            }}
          >
            <div className="grid gap-4 sm:grid-cols-2">
              {CREDENTIALS[provider].map((c) => (
                <Field key={c.name} label={c.label} htmlFor={`cred-${c.name}`}>
                  <Input
                    id={`cred-${c.name}`}
                    type={c.secret ? "password" : "text"}
                    autoComplete="off"
                    value={creds[c.name] ?? ""}
                    onChange={(e) => setCreds((s) => ({ ...s, [c.name]: e.target.value }))}
                  />
                </Field>
              ))}
            </div>
            {webhookUrl && (
              <div className="flex flex-col gap-2 rounded-xl bg-surface-2/60 p-3 sm:flex-row sm:items-center">
                <div className="min-w-0 flex-1">
                  <p className="text-[13px] font-medium">Webhook URL</p>
                  <p className="truncate font-mono text-xs text-muted">{webhookUrl}</p>
                </div>
                <CopyButton value={webhookUrl} />
              </div>
            )}
            <div className="flex justify-end">
              <Button type="submit" loading={connect.isPending} disabled={!CREDENTIALS[provider].some((c) => creds[c.name])}>
                <Plug /> Connect {label}
              </Button>
            </div>
          </form>
        )}
      </CardBody>
    </Card>
  )
}

export function PaymentsOverviewView() {
  const provider = useProvider()
  const api = paymentsApi(provider)
  const summary = useQuery({ queryKey: ["payments", provider, "summary"], queryFn: api.summary })
  const recent = useQuery({ queryKey: ["payments", provider, "requests", "recent"], queryFn: () => api.requests({ per_page: 5 }) })
  const cur = summary.data?.currency ?? "USD"
  const money = (n: number) => formatCurrency(n, cur)

  return (
    <>
      <PageHeader title="Payments" description="Collect payments with links and QR codes you send in WhatsApp." />
      <CommerceNav />
      <PaymentsToolbar />
      <ConnectionCard provider={provider} />
      <div className="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <StatCard label="Collected" value={summary.data?.total_collected} format={money} loading={summary.isLoading} icon={<Wallet />} />
        <StatCard label="Awaiting payment" value={summary.data?.pending_amount} format={money} loading={summary.isLoading} tone="warning" />
        <StatCard label="Paid requests" value={summary.data?.paid_count} loading={summary.isLoading} tone="accent" hint={summary.data?.requests_count !== undefined ? `of ${summary.data.requests_count} sent` : undefined} />
        <StatCard label="Refunded" value={summary.data?.refunded_amount} format={money} loading={summary.isLoading} tone="danger" />
      </div>
      {summary.error && <ErrorState error={summary.error} onRetry={() => summary.refetch()} />}
      <h2 className="mb-3 text-lg font-semibold">Latest payment requests</h2>
      <DataTable
        rows={recent.data?.items ?? []}
        rowKey={(r) => r.id}
        loading={recent.isLoading}
        error={recent.error}
        onRetry={() => recent.refetch()}
        empty={{ title: "No payment requests yet", description: "Create a payment link or QR code to start collecting." }}
        columns={[
          { key: "desc", header: "Description", cell: (r) => <span className="font-medium">{r.description ?? "Payment"}</span> },
          { key: "customer", header: "Customer", cell: (r) => r.contact?.name ?? <span className="text-muted">Anyone with the link</span> },
          { key: "amount", header: "Amount", cell: (r) => <span className="tabular-nums">{formatCurrency(r.amount, r.currency)}</span> },
          { key: "status", header: "Status", cell: (r) => <StatusBadge status={r.status} /> },
          { key: "created", header: "Created", hideOnMobile: true, cell: (r) => <span className="text-muted">{formatDate(r.created_at, true)}</span> },
        ]}
      />
    </>
  )
}
