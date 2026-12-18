"use client"

import { useState } from "react"
import { useRouter } from "next/navigation"
import { keepPreviousData, useQuery } from "@tanstack/react-query"
import { LifeBuoy, Paperclip, Plus, X } from "lucide-react"
import { supportTicketsApi, type TicketBody } from "@/api/support.api"
import { Badge, type Tone } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input, Select, Textarea } from "@/components/ui/input"
import { Tabs } from "@/components/ui/tabs"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { SubNav } from "@/components/shared/sub-nav"
import { useDebounce } from "@/hooks/use-debounce"
import { useMutate } from "@/hooks/use-mutate"
import { ApiError, errorMessage } from "@/lib/http"
import { humanize, timeAgo } from "@/lib/utils"
import type { DealPriority, SupportTicket, TicketCategory, TicketStatus } from "@/types/crm"
import { T, useT } from "@/lib/i18n"

export const TICKET_STATUS: Record<TicketStatus, { label: string; tone: Tone }> = {
  open: { label: "Waiting for support", tone: "primary" },
  pending: { label: "Waiting for you", tone: "warning" },
  resolved: { label: "Resolved", tone: "success" },
  closed: { label: "Closed", tone: "neutral" },
}

export const TICKET_CATEGORY: Record<TicketCategory, string> = {
  general: "General question",
  technical: "Something isn't working",
  billing: "Billing",
  account: "Account",
  feature_request: "Feature request",
}

const ACCEPT = "image/png,image/jpeg,image/webp,application/pdf"
const MAX_BYTES = 10 * 1024 * 1024

/** One optional screenshot or PDF. */
export function AttachmentField({ file, onChange, error }: { file: File | null; onChange: (f: File | null) => void; error?: string }) {
  const [tooBig, setTooBig] = useState(false)
  const t = useT()
  return (
    <div>
      {file ? (
        <span className="inline-flex max-w-full items-center gap-2 rounded-lg bg-surface-2 px-3 py-1.5 text-sm">
          <Paperclip className="size-4 shrink-0 text-muted" />
          <span className="truncate">{file.name}</span>
          <button type="button" aria-label={t("Remove file")} onClick={() => onChange(null)} className="text-muted hover:text-fg">
            <X className="size-4" />
          </button>
        </span>
      ) : (
        <label className="inline-flex cursor-pointer items-center gap-2 rounded-lg border border-border px-3 py-1.5 text-sm text-muted focus-within:border-primary hover:border-primary/50 hover:text-fg">
          <Paperclip className="size-4" /> <T>Attach an image or PDF</T>
          <input
            type="file"
            accept={ACCEPT}
            className="sr-only"
            onChange={(e) => {
              const f = e.target.files?.[0] ?? null
              setTooBig(!!f && f.size > MAX_BYTES)
              if (f && f.size <= MAX_BYTES) onChange(f)
            }}
          />
        </label>
      )}
      {(tooBig || error) && <p className="mt-1.5 text-xs text-danger">{tooBig ? t("Choose a file up to 10 MB.") : error && t(error)}</p>}
    </div>
  )
}

function NewTicketDialog({ onClose }: { onClose: () => void }) {
  const router = useRouter()
  const [form, setForm] = useState<TicketBody>({ subject: "", category: "general", priority: "medium", body: "", attachment: null })
  const [errors, setErrors] = useState<Record<string, string>>({})
  const tr = useT()
  const create = useMutate(supportTicketsApi.create, {
    success: "Ticket sent",
    invalidate: [["support-tickets"]],
    onSuccess: (t) => router.push(`/help/tickets/details?id=${t.id}`),
    silent: true,
  })
  const submit = () => {
    const missing: Record<string, string> = {}
    if (!form.subject.trim()) missing.subject = "Subject is required"
    if (!form.body.trim()) missing.body = "Describe what you need"
    setErrors(missing)
    if (Object.keys(missing).length) return
    create.mutate(form, {
      onError: (e) =>
        setErrors(e instanceof ApiError && e.errors ? Object.fromEntries(Object.entries(e.errors).map(([k, v]) => [k, v[0]])) : { form: errorMessage(e) }),
    })
  }
  return (
    <Dialog
      open
      onClose={onClose}
      title="New support ticket"
      description="Tell us what you were doing and what you expected to happen."
      size="lg"
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button onClick={submit} loading={create.isPending}>
            Send ticket
          </Button>
        </>
      }
    >
      <form
        className="grid grid-cols-1 gap-4 sm:grid-cols-2"
        onSubmit={(e) => {
          e.preventDefault()
          submit()
        }}
      >
        {errors.form && (
          <p role="alert" className="rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger sm:col-span-2">
            {tr(errors.form)}
          </p>
        )}
        <Field label="Subject" required htmlFor="tk-subject" error={errors.subject} className="sm:col-span-2">
          <Input id="tk-subject" maxLength={255} value={form.subject} onChange={(e) => setForm({ ...form, subject: e.target.value })} autoFocus />
        </Field>
        <Field label="Topic" htmlFor="tk-category">
          <Select id="tk-category" value={form.category} onChange={(e) => setForm({ ...form, category: e.target.value as TicketCategory })}>
            {Object.entries(TICKET_CATEGORY).map(([v, l]) => (
              <option key={v} value={v}>
                {l}
              </option>
            ))}
          </Select>
        </Field>
        <Field label="Priority" htmlFor="tk-priority">
          <Select id="tk-priority" value={form.priority} onChange={(e) => setForm({ ...form, priority: e.target.value as DealPriority })}>
            <option value="low">Low</option>
            <option value="medium">Medium</option>
            <option value="high">High</option>
          </Select>
        </Field>
        <Field label="Message" required htmlFor="tk-body" error={errors.body} className="sm:col-span-2">
          <Textarea id="tk-body" maxLength={10000} className="min-h-36" value={form.body} onChange={(e) => setForm({ ...form, body: e.target.value })} />
        </Field>
        <div className="sm:col-span-2">
          <AttachmentField file={form.attachment ?? null} onChange={(attachment) => setForm({ ...form, attachment })} error={errors.attachment} />
        </div>
      </form>
    </Dialog>
  )
}

type Filter = "" | TicketStatus

export function TicketsView() {
  const router = useRouter()
  const [status, setStatus] = useState<Filter>("")
  const [page, setPage] = useState(1)
  const [search, setSearch] = useState("")
  const [creating, setCreating] = useState(false)
  const tr = useT()
  const debounced = useDebounce(search.trim(), 300)
  const q = useQuery({
    queryKey: ["support-tickets", { status, page, debounced }],
    queryFn: () => supportTicketsApi.list({ status: status || undefined, page, search: debounced || undefined }),
    placeholderData: keepPreviousData,
  })
  const counts = q.data?.counts
  const add = (
    <Button onClick={() => setCreating(true)}>
      <Plus /> New ticket
    </Button>
  )
  return (
    <>
      <PageHeader title="Support tickets" description="Ask the OmniConnect team for help, and follow the answers here." actions={add}>
        <SubNav
          items={[
            { label: "Guides", href: "/help" },
            { label: "Support tickets", href: "/help/tickets" },
          ]}
        />
      </PageHeader>
      <Tabs<Filter>
        className="mb-3"
        size="sm"
        value={status}
        onChange={(v) => {
          setStatus(v)
          setPage(1)
        }}
        items={[{ value: "", label: "All", count: counts?.all }, ...(Object.keys(TICKET_STATUS) as TicketStatus[]).map((s) => ({ value: s, label: TICKET_STATUS[s].label, count: counts?.[s] }))]}
      />
      <DataTable<SupportTicket>
        rows={q.data?.items ?? []}
        rowKey={(t) => t.id}
        loading={q.isLoading}
        fetching={q.isFetching}
        error={q.error}
        onRetry={() => q.refetch()}
        pagination={q.data?.pagination}
        onPageChange={setPage}
        search={search}
        onSearch={(s) => {
          setSearch(s)
          setPage(1)
        }}
        searchPlaceholder="Search subject or number"
        onRowClick={(t) => router.push(`/help/tickets/details?id=${t.id}`)}
        empty={{ title: status ? "No tickets with this status" : "No tickets yet", icon: <LifeBuoy />, description: status ? undefined : "Send one when a guide doesn't answer your question.", action: status ? undefined : add }}
        columns={[
          {
            key: "subject",
            header: "Ticket",
            cell: (t) => (
              <span className="block min-w-0">
                <span className="block truncate font-medium">{t.subject}</span>
                <span className="block text-xs text-muted">
                  #{t.number}
                  {t.requested_by ? `, ${t.requested_by}` : ""}
                </span>
              </span>
            ),
          },
          { key: "category", header: "Topic", hideOnMobile: true, cell: (t) => <span className="text-muted">{tr(TICKET_CATEGORY[t.category])}</span> },
          { key: "priority", header: "Priority", hideOnMobile: true, cell: (t) => <Badge tone={t.priority === "high" ? "danger" : "neutral"}>{tr(humanize(t.priority))}</Badge> },
          { key: "status", header: "Status", cell: (t) => <Badge tone={TICKET_STATUS[t.status].tone}>{tr(TICKET_STATUS[t.status].label)}</Badge> },
          { key: "updated", header: "Last reply", hideOnMobile: true, cell: (t) => <span className="text-muted">{timeAgo(t.last_reply_at ?? t.created_at)}</span> },
        ]}
      />
      {creating && <NewTicketDialog onClose={() => setCreating(false)} />}
    </>
  )
}
