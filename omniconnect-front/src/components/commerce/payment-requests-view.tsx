"use client"

/* eslint-disable @next/next/no-img-element */
import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { Ban, ExternalLink, MoreHorizontal, Plus, QrCode, RefreshCw, Send } from "lucide-react"
import { StatusBadge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input, Select, Textarea } from "@/components/ui/input"
import { Menu } from "@/components/ui/menu"
import { Switch } from "@/components/ui/switch"
import { Skeleton } from "@/components/ui/skeleton"
import { CopyButton } from "@/components/shared/copy-button"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { ErrorState } from "@/components/shared/states"
import { confirm } from "@/components/shared/confirm"
import { CommerceNav } from "@/components/commerce/commerce-nav"
import { ContactPicker } from "@/components/commerce/commerce-shared"
import { PaymentsToolbar, providerCurrency, usePaymentConnection, useProvider } from "@/components/commerce/payments-shared"
import { paymentsApi, type PaymentKind, type PaymentProvider, type PaymentRequestBody } from "@/api/commerce.api"
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import { formatCurrency, formatDate, humanize } from "@/lib/utils"
import { translate, useT } from "@/lib/i18n"
import type { Contact, PaymentRequest } from "@/types/models"

const EXPIRY_OPTIONS = [
  { value: "", label: "Default" },
  { value: "60", label: "1 hour" },
  { value: "1440", label: "1 day" },
  { value: "10080", label: "7 days" },
]

const TAX_LABELS: Record<string, string> = { "digital-goods-service": "Digital goods or services", saas: "Software (SaaS)", ebooks: "E-books" }

function payUrl(r: PaymentRequest): string | null {
  return r.short_url ?? r.checkout_url ?? null
}

function amountLabel(r: PaymentRequest, cur: string) {
  return r.amount === null || r.amount === undefined ? translate("Customer chooses") : formatCurrency(r.amount, (r.currency || cur).toUpperCase())
}

function blobToDataUrl(blob: Blob): Promise<string> {
  return new Promise((resolve, reject) => {
    const reader = new FileReader()
    reader.onload = () => resolve(String(reader.result))
    reader.onerror = () => reject(reader.error ?? new Error("Could not read the QR code"))
    reader.readAsDataURL(blob)
  })
}

function QrDialog({ provider, request, onClose, cur }: { provider: PaymentProvider; request: PaymentRequest | null; onClose: () => void; cur: string }) {
  const q = useQuery({
    queryKey: ["payments", provider, "qr", request?.id],
    // A data URL needs no revoking, so the image survives re-renders and remounts.
    queryFn: () => paymentsApi(provider).qr(request!.id).then(blobToDataUrl),
    enabled: !!request,
    staleTime: 5 * 60_000,
  })
  const t = useT()
  const src = q.data ?? null
  return (
    <Dialog
      open={!!request}
      onClose={onClose}
      title="Payment QR code"
      description={request ? `${request.description ?? t("Payment")} · ${amountLabel(request, cur)}` : undefined}
      size="sm"
    >
      <div className="flex flex-col items-center gap-4 py-2">
        {q.isLoading ? (
          <Skeleton className="size-56 rounded-2xl" />
        ) : q.error ? (
          <ErrorState error={q.error} onRetry={() => q.refetch()} />
        ) : src ? (
          <>
            <img src={src} alt={t("Payment QR code")} className="size-56 rounded-2xl border border-border bg-white object-contain p-3" />
            <a href={src} download={`payment-${request?.id}.png`} className="text-sm font-medium text-primary hover:underline">
              {t("Download QR code")}
            </a>
          </>
        ) : null}
      </div>
    </Dialog>
  )
}

function CreateDialog({ provider, kind, open, onClose }: { provider: PaymentProvider; kind: PaymentKind; open: boolean; onClose: () => void }) {
  const t = useT()
  const connection = usePaymentConnection(provider)
  const cur = providerCurrency(provider, connection.data?.currency)
  const categories = Array.isArray(connection.data?.tax_categories) ? connection.data.tax_categories : []
  const qr = kind === "qr_code"
  const [amount, setAmount] = useState("")
  const [description, setDescription] = useState("")
  const [contact, setContact] = useState<Contact | null>(null)
  const [send, setSend] = useState(true)
  const [message, setMessage] = useState("")
  const [expiry, setExpiry] = useState("")
  const [usage, setUsage] = useState<"single_use" | "multiple_use">("single_use")
  const [tax, setTax] = useState("")
  const [errors, setErrors] = useState<Record<string, string>>({})
  const openAmount = kind === "qr_code" && usage === "multiple_use"

  const reset = () => {
    setAmount("")
    setDescription("")
    setContact(null)
    setSend(true)
    setMessage("")
    setExpiry("")
    setUsage("single_use")
    setTax("")
    setErrors({})
  }
  const close = () => {
    reset()
    onClose()
  }
  const create = useMutate((body: PaymentRequestBody) => paymentsApi(provider).create(body), {
    success: () =>
      contact && send
        ? t(qr ? "QR code sent to {name}" : "Payment link sent to {name}", { name: contact.name })
        : t(qr ? "QR code created" : "Payment link created"),
    invalidate: [["payments", provider]],
    onSuccess: close,
  })

  const submit = () => {
    const errs: Record<string, string> = {}
    const n = Number(amount)
    if (!openAmount && !(n >= 1)) errs.amount = t("Enter an amount of at least {amount}", { amount: formatCurrency(1, cur) })
    if (openAmount && amount && !(n >= 1)) errs.amount = t("Enter an amount of at least {amount}, or leave it empty", { amount: formatCurrency(1, cur) })
    if (!description.trim()) errs.description = "Say what the payment is for"
    if (provider === "creem" && categories.length > 1 && !tax) errs.tax = "Choose what this payment is for"
    setErrors(errs)
    if (Object.keys(errs).length) return
    create.mutate({
      kind,
      amount: amount ? n : null,
      description: description.trim(),
      contact_id: contact?.id ?? null,
      send: !!contact && send,
      message: contact && send && message.trim() ? message.trim() : null,
      expiry_minutes: expiry ? Number(expiry) : null,
      usage: kind === "qr_code" ? usage : "single_use",
      ...(provider === "creem" && tax ? { tax_category: tax } : {}),
    })
  }

  return (
    <Dialog
      open={open}
      onClose={close}
      title={qr ? "New QR code" : "New payment link"}
      description={t("Collected through your {provider} account in {currency}.", { provider: provider === "razorpay" ? "Razorpay" : "Creem", currency: cur })}
      footer={
        <>
          <Button variant="ghost" onClick={close}>
            Cancel
          </Button>
          <Button loading={create.isPending} onClick={submit}>
            {contact && send ? <Send /> : null} {contact && send ? "Create and send" : "Create"}
          </Button>
        </>
      }
    >
      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
        {kind === "qr_code" && (
          <Field label="Who can pay" htmlFor="pr-usage" className="sm:col-span-2">
            <Select id="pr-usage" value={usage} onChange={(e) => setUsage(e.target.value as "single_use" | "multiple_use")}>
              <option value="single_use">One payment (closes once paid)</option>
              <option value="multiple_use">Many payments (a reusable QR code)</option>
            </Select>
          </Field>
        )}
        <Field label={t("Amount ({currency})", { currency: cur })} htmlFor="pr-amount" required={!openAmount} error={errors.amount} hint={openAmount ? "Leave empty to let the customer enter the amount." : undefined}>
          <Input id="pr-amount" type="number" min={1} step="0.01" value={amount} onChange={(e) => setAmount(e.target.value)} aria-invalid={!!errors.amount} />
        </Field>
        <Field label="Expires" htmlFor="pr-expiry">
          <Select id="pr-expiry" value={expiry} onChange={(e) => setExpiry(e.target.value)}>
            {EXPIRY_OPTIONS.map((o) => (
              <option key={o.value} value={o.value}>
                {o.label}
              </option>
            ))}
          </Select>
        </Field>
        <Field label="What is it for?" htmlFor="pr-desc" required error={errors.description} className="sm:col-span-2">
          <Input id="pr-desc" value={description} onChange={(e) => setDescription(e.target.value)} placeholder="Order #1042" maxLength={2048} aria-invalid={!!errors.description} />
        </Field>
        {provider === "creem" && categories.length > 1 && (
          <Field label="Type of sale" htmlFor="pr-tax" required error={errors.tax} className="sm:col-span-2">
            <Select id="pr-tax" value={tax} onChange={(e) => setTax(e.target.value)}>
              <option value="">Choose…</option>
              {categories.map((c) => (
                <option key={c} value={c}>
                  {TAX_LABELS[c] ?? humanize(c)}
                </option>
              ))}
            </Select>
          </Field>
        )}
        <Field label="Customer (optional)" className="sm:col-span-2" hint="Pick a contact to send the request in their WhatsApp chat.">
          <ContactPicker value={contact} onChange={setContact} />
        </Field>
        {contact && (
          <>
            <label className="flex items-center gap-3 text-sm sm:col-span-2">
              <Switch checked={send} onCheckedChange={setSend} label={t("Send it in the chat now")} />
              {t("Send it in {name}'s WhatsApp chat now", { name: contact.name })}
            </label>
            {send && (
              <Field label="Message (optional)" htmlFor="pr-msg" className="sm:col-span-2">
                <Textarea id="pr-msg" value={message} onChange={(e) => setMessage(e.target.value)} maxLength={1024} className="min-h-[72px]" placeholder="Here is the payment link for your order." />
              </Field>
            )}
          </>
        )}
      </div>
    </Dialog>
  )
}

function SendDialog({ provider, request, onClose }: { provider: PaymentProvider; request: PaymentRequest | null; onClose: () => void }) {
  const t = useT()
  const [contact, setContact] = useState<Contact | null>(null)
  const [message, setMessage] = useState("")
  const target = request?.contact ? { id: request.contact.id } : contact
  const close = () => {
    setContact(null)
    setMessage("")
    onClose()
  }
  const send = useMutate(() => paymentsApi(provider).send(request!.id, { contact_id: target!.id, ...(message.trim() ? { message: message.trim() } : {}) }), {
    success: "Sent in the WhatsApp chat",
    invalidate: [["payments", provider]],
    onSuccess: close,
  })
  return (
    <Dialog
      open={!!request}
      onClose={close}
      title="Send on WhatsApp"
      description={request?.description ?? undefined}
      size="sm"
      footer={
        <>
          <Button variant="ghost" onClick={close}>
            Cancel
          </Button>
          <Button loading={send.isPending} disabled={!target} onClick={() => send.mutate()}>
            <Send /> Send
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        {request?.contact ? (
          <p className="text-sm">
            {t("Sends to {name}'s latest chat. WhatsApp only delivers it if they messaged you in the last 24 hours.", { name: request.contact.name })}
          </p>
        ) : (
          <Field label="Customer" required>
            <ContactPicker value={contact} onChange={setContact} />
          </Field>
        )}
        <Field label="Message (optional)" htmlFor="send-msg">
          <Textarea id="send-msg" value={message} onChange={(e) => setMessage(e.target.value)} maxLength={1024} className="min-h-[72px]" />
        </Field>
      </div>
    </Dialog>
  )
}

export function PaymentRequestsView({ type }: { type: "link" | "qr" }) {
  const t = useT()
  const provider = useProvider()
  const kind: PaymentKind = type === "qr" ? "qr_code" : "payment_link"
  const api = paymentsApi(provider)
  const connection = usePaymentConnection(provider)
  const cur = providerCurrency(provider, connection.data?.currency)
  const [status, setStatus] = useState("")
  const list = useList<PaymentRequest>(["payments", provider, "requests", kind], (p) => api.requests({ ...p, kind }), { filters: { status: status || undefined } })
  const [creating, setCreating] = useState(false)
  const [qrFor, setQrFor] = useState<PaymentRequest | null>(null)
  const [sendFor, setSendFor] = useState<PaymentRequest | null>(null)
  const inv = { invalidate: [["payments", provider]] }
  const close = useMutate((id: string) => api.close(id), { success: "Request cancelled", ...inv })
  const refresh = useMutate((id: string) => api.refresh(id), { success: (r) => (r?.status === "paid" ? "Paid" : "Status refreshed"), ...inv })
  const qr = type === "qr"
  const providerName = provider === "razorpay" ? "Razorpay" : "Creem"
  const connected = !!connection.data?.connected
  const newButton = (size?: "sm") => (
    <Button size={size} onClick={() => setCreating(true)} disabled={!connected} title={connected ? undefined : t("Connect {provider} first", { provider: providerName })}>
      <Plus /> {qr ? t("New QR code") : t("New payment link")}
    </Button>
  )

  return (
    <>
      <PageHeader
        title={type === "qr" ? "QR codes" : "Payment links"}
        description={type === "qr" ? "QR codes customers scan to pay, sent in the chat or printed." : "Links you send in a chat that open a secure checkout."}
        actions={newButton()}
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
        searchPlaceholder={qr ? "Search QR codes" : "Search payment links"}
        toolbar={
          <Select aria-label={t("Status")} value={status} onChange={(e) => { setStatus(e.target.value); list.setPage(1) }} className="h-9 w-36">
            <option value="">All statuses</option>
            {["active", "paid", "expired", "cancelled"].map((s) => <option key={s} value={s}>{humanize(s)}</option>)}
          </Select>
        }
        empty={{
          title: qr ? "No QR codes yet" : "No payment links yet",
          description: connected ? "Create one and send it to a customer in a chat." : t("Connect your {provider} account on the Overview tab first.", { provider: providerName }),
          action: newButton("sm"),
        }}
        columns={[
          {
            key: "desc",
            header: "Description",
            cell: (r) => (
              <div>
                <p className="font-medium">{r.description ?? r.name ?? t("Payment")}</p>
                {r.usage === "multiple_use" && <p className="text-xs text-muted">{t("Reusable")}</p>}
              </div>
            ),
          },
          { key: "customer", header: "Customer", cell: (r) => r.contact?.name ?? <span className="text-muted">{t("Anyone")}</span> },
          { key: "amount", header: "Amount", cell: (r) => <span className="font-medium tabular-nums">{amountLabel(r, cur)}</span> },
          { key: "status", header: "Status", cell: (r) => <StatusBadge status={r.status} /> },
          {
            key: "link",
            header: type === "qr" ? "QR" : "Link",
            cell: (r) =>
              type === "qr" ? (
                <Button variant="outline" size="sm" onClick={() => setQrFor(r)}>
                  <QrCode /> Show
                </Button>
              ) : payUrl(r) ? (
                <CopyButton value={payUrl(r)!} label="Copy link" />
              ) : (
                <span className="text-muted">—</span>
              ),
          },
          { key: "expires", header: "Expires", hideOnMobile: true, cell: (r) => <span className="text-muted">{formatDate(r.expires_at, true)}</span> },
          {
            key: "actions",
            header: <span className="sr-only">{t("Actions")}</span>,
            className: "w-12 text-right",
            cell: (r) => (
              <Menu
                portal
                trigger={(p) => (
                  <Button variant="ghost" size="icon-sm" aria-label="Request actions" {...p}>
                    <MoreHorizontal />
                  </Button>
                )}
                items={[
                  { label: "Send on WhatsApp", icon: <Send />, onSelect: () => setSendFor(r), hidden: r.status !== "active" },
                  { label: "Open checkout", icon: <ExternalLink />, onSelect: () => window.open(payUrl(r)!, "_blank", "noopener"), hidden: !payUrl(r) },
                  { label: "Refresh status", icon: <RefreshCw />, onSelect: () => refresh.mutate(r.id) },
                  {
                    label: "Cancel request",
                    icon: <Ban />,
                    danger: true,
                    hidden: r.status !== "active",
                    onSelect: async () => {
                      if (await confirm({ title: qr ? "Cancel this QR code?" : "Cancel this payment link?", description: "The customer won't be able to pay with it any more.", danger: true, confirmLabel: "Cancel request" }))
                        close.mutate(r.id)
                    },
                  },
                ]}
              />
            ),
          },
        ]}
      />
      <CreateDialog provider={provider} kind={kind} open={creating} onClose={() => setCreating(false)} />
      <SendDialog provider={provider} request={sendFor} onClose={() => setSendFor(null)} />
      <QrDialog provider={provider} request={qrFor} onClose={() => setQrFor(null)} cur={cur} />
    </>
  )
}
