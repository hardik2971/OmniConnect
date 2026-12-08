"use client"

/* eslint-disable @next/next/no-img-element */
import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { Ban, ExternalLink, MoreHorizontal, Plus, QrCode, RefreshCw, Send } from "lucide-react"
import { StatusBadge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Menu } from "@/components/ui/menu"
import { Skeleton } from "@/components/ui/skeleton"
import { CopyButton } from "@/components/shared/copy-button"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { ResourceFormDialog } from "@/components/shared/resource-form"
import { ErrorState } from "@/components/shared/states"
import { confirm } from "@/components/shared/confirm"
import { CommerceNav } from "@/components/commerce/commerce-nav"
import { PaymentsToolbar, useProvider } from "@/components/commerce/payments-shared"
import { paymentsApi, type PaymentProvider } from "@/api/commerce.api"
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import { formatCurrency, formatDate } from "@/lib/utils"
import type { PaymentRequest } from "@/types/models"

function QrDialog({ provider, request, onClose }: { provider: PaymentProvider; request: PaymentRequest | null; onClose: () => void }) {
  const q = useQuery({
    queryKey: ["payments", provider, "qr", request?.id],
    queryFn: () => paymentsApi(provider).qr(request!.id),
    enabled: !!request,
  })
  const src = q.data?.image_url ?? q.data?.data_url ?? q.data?.qr_url
  return (
    <Dialog open={!!request} onClose={onClose} title="Payment QR code" description={request ? `${request.description ?? "Payment"} for ${formatCurrency(request.amount, request.currency)}` : undefined} size="sm">
      <div className="flex flex-col items-center gap-4 py-2">
        {q.isLoading ? (
          <Skeleton className="size-56 rounded-2xl" />
        ) : q.error ? (
          <ErrorState error={q.error} onRetry={() => q.refetch()} />
        ) : src ? (
          <>
            <img src={src} alt="Payment QR code" className="size-56 rounded-2xl border border-border bg-white p-3" />
            <a href={src} download={`payment-${request?.id}.png`} target="_blank" rel="noreferrer" className="text-sm font-medium text-primary hover:underline">
              Download QR code
            </a>
          </>
        ) : (
          <p className="text-sm text-muted">The QR code isn&apos;t ready yet. Refresh the request and try again.</p>
        )}
      </div>
    </Dialog>
  )
}

export function PaymentRequestsView({ type }: { type: "link" | "qr" }) {
  const provider = useProvider()
  const api = paymentsApi(provider)
  const key = ["payments", provider, "requests", type]
  const list = useList<PaymentRequest>(key, (p) => api.requests({ ...p, type }))
  const [creating, setCreating] = useState(false)
  const [qrFor, setQrFor] = useState<PaymentRequest | null>(null)
  const inv = { invalidate: [["payments", provider]] }
  const create = useMutate((v: Record<string, unknown>) => api.create({ ...(v as { amount: number }), type }), {
    success: type === "qr" ? "QR code created" : "Payment link created",
    ...inv,
  })
  const send = useMutate((id: string) => api.send(id), { success: "Sent to the customer on WhatsApp", ...inv })
  const close = useMutate((id: string) => api.close(id), { success: "Request closed", ...inv })
  const refresh = useMutate((id: string) => api.refresh(id), { success: "Status refreshed", ...inv })
  const noun = type === "qr" ? "QR code" : "payment link"

  return (
    <>
      <PageHeader
        title={type === "qr" ? "QR codes" : "Payment links"}
        description={type === "qr" ? "Printable or shareable QR codes customers scan to pay." : "Links you send in a chat that open a secure checkout."}
        actions={
          <Button onClick={() => setCreating(true)}>
            <Plus /> New {noun}
          </Button>
        }
      />
      <CommerceNav />
      <PaymentsToolbar />
      <DataTable<PaymentRequest>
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
        searchPlaceholder={`Search ${noun}s`}
        empty={{
          title: `No ${noun}s yet`,
          description: "Create one and send it to a customer in a chat.",
          action: (
            <Button size="sm" onClick={() => setCreating(true)}>
              <Plus /> New {noun}
            </Button>
          ),
        }}
        columns={[
          {
            key: "desc",
            header: "Description",
            cell: (r) => (
              <div>
                <p className="font-medium">{r.description ?? "Payment"}</p>
                {r.reference_id && <p className="text-xs text-muted">Ref {r.reference_id}</p>}
              </div>
            ),
          },
          { key: "customer", header: "Customer", cell: (r) => r.contact?.name ?? <span className="text-muted">Anyone</span> },
          { key: "amount", header: "Amount", cell: (r) => <span className="font-medium tabular-nums">{formatCurrency(r.amount, r.currency)}</span> },
          { key: "status", header: "Status", cell: (r) => <StatusBadge status={r.status} /> },
          {
            key: "link",
            header: type === "qr" ? "QR" : "Link",
            cell: (r) =>
              type === "qr" ? (
                <Button variant="outline" size="sm" onClick={() => setQrFor(r)}>
                  <QrCode /> Show
                </Button>
              ) : r.short_url ? (
                <CopyButton value={r.short_url} label="Copy link" />
              ) : (
                <span className="text-muted">—</span>
              ),
          },
          { key: "expires", header: "Expires", hideOnMobile: true, cell: (r) => <span className="text-muted">{formatDate(r.expires_at, true)}</span> },
          {
            key: "actions",
            header: <span className="sr-only">Actions</span>,
            className: "w-12 text-right",
            cell: (r) => (
              <Menu
                trigger={(p) => (
                  <Button variant="ghost" size="icon-sm" aria-label="Request actions" {...p}>
                    <MoreHorizontal />
                  </Button>
                )}
                items={[
                  { label: "Send on WhatsApp", icon: <Send />, onSelect: () => send.mutate(r.id), hidden: !r.contact },
                  { label: "Open checkout", icon: <ExternalLink />, onSelect: () => window.open(r.short_url!, "_blank", "noopener"), hidden: !r.short_url },
                  { label: "Refresh status", icon: <RefreshCw />, onSelect: () => refresh.mutate(r.id) },
                  {
                    label: "Close request",
                    icon: <Ban />,
                    danger: true,
                    hidden: ["paid", "closed", "cancelled", "expired"].includes(r.status),
                    onSelect: async () => {
                      if (await confirm({ title: `Close this ${noun}?`, description: "The customer won't be able to pay with it any more.", danger: true, confirmLabel: "Close request" }))
                        close.mutate(r.id)
                    },
                  },
                ]}
              />
            ),
          },
        ]}
      />
      <ResourceFormDialog
        open={creating}
        onClose={() => setCreating(false)}
        title={`New ${noun}`}
        submitLabel="Create"
        onSubmit={(v) => create.mutateAsync(v)}
        fields={[
          { name: "amount", label: "Amount", type: "number", required: true, min: 0 },
          { name: "currency", label: "Currency", placeholder: "USD", defaultValue: "USD" },
          { name: "description", label: "What is it for?", required: true, full: true, placeholder: "Order #1042" },
          { name: "contact_id", label: "Contact ID (optional)", hint: "Set it to send the request in that contact's chat.", full: true },
          { name: "expires_at", label: "Expires", type: "datetime", full: true },
        ]}
      />
      <QrDialog provider={provider} request={qrFor} onClose={() => setQrFor(null)} />
    </>
  )
}
