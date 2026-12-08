"use client"

import { useState } from "react"
import { useSearchParams } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { CalendarClock, RotateCw, Send } from "lucide-react"
import { campaignsApi } from "@/api/campaigns.api"
import { Button } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input, Select } from "@/components/ui/input"
import { StatusBadge } from "@/components/ui/badge"
import { Skeleton } from "@/components/ui/skeleton"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { ErrorState } from "@/components/shared/states"
import { confirm } from "@/components/shared/confirm"
import { CampaignFunnel } from "@/components/campaigns/campaign-stats"
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import { formatDate, formatNumber, humanize } from "@/lib/utils"
import type { CampaignRecipient } from "@/types/models"

export function CampaignDetailsView() {
  const id = useSearchParams().get("id") ?? ""
  const [status, setStatus] = useState("")
  const [scheduling, setScheduling] = useState(false)
  const [when, setWhen] = useState("")
  const q = useQuery({
    queryKey: ["campaigns", id],
    queryFn: () => campaignsApi.get(id),
    enabled: !!id,
    refetchInterval: (query) => (["running", "processing"].includes(query.state.data?.status ?? "") ? 5000 : false),
  })
  const recipients = useList<CampaignRecipient>(["campaigns", id, "recipients"], (p) => campaignsApi.recipients(id, p), {
    filters: { status: status || undefined },
    enabled: !!id,
  })
  const inv = [["campaigns"]]
  const sendNow = useMutate(() => campaignsApi.sendNow(id), { success: "Campaign is sending", invalidate: inv })
  const resendFailed = useMutate(() => campaignsApi.resendFailed(id), { success: "Retrying failed messages", invalidate: inv })
  const resendOne = useMutate((cid: string) => campaignsApi.resendRecipient(id, cid), { success: "Message re-sent", invalidate: inv })
  const schedule = useMutate(() => campaignsApi.schedule(id, { scheduled_at: new Date(when).toISOString(), timezone: Intl.DateTimeFormat().resolvedOptions().timeZone }), {
    success: "Campaign scheduled",
    invalidate: inv,
    onSuccess: () => setScheduling(false),
  })

  if (!id) return <ErrorState error={new Error("No campaign selected. Open one from the campaigns list.")} />
  if (q.error) return <ErrorState error={q.error} onRetry={() => q.refetch()} />
  const c = q.data

  return (
    <>
      <PageHeader
        back="/campaigns"
        title={q.isLoading ? <Skeleton className="h-8 w-64" /> : c?.name || "Untitled campaign"}
        description={c ? `Template ${c.message_template?.name ?? "—"}, audience ${c.segment?.name ?? humanize(c.audience_type ?? "")}` : undefined}
        actions={
          c && (
            <>
              <StatusBadge status={c.status} />
              {["draft", "scheduled"].includes(c.status) && (
                <>
                  <Button variant="outline" onClick={() => setScheduling(true)}>
                    <CalendarClock /> {c.status === "scheduled" ? "Reschedule" : "Schedule"}
                  </Button>
                  <Button
                    onClick={async () => {
                      if (await confirm({ title: "Send this campaign now?", confirmLabel: "Send now" })) sendNow.mutate(undefined)
                    }}
                    loading={sendNow.isPending}
                  >
                    <Send /> Send now
                  </Button>
                </>
              )}
              {(c.failed_count ?? 0) > 0 && (
                <Button variant="outline" loading={resendFailed.isPending} onClick={() => resendFailed.mutate(undefined)}>
                  <RotateCw /> Retry {formatNumber(c.failed_count)} failed
                </Button>
              )}
            </>
          )
        }
      />

      <div className="mb-6 grid gap-6 lg:grid-cols-[1.4fr_1fr]">
        <Card>
          <CardHeader title="Delivery" description={`${formatNumber(c?.total_recipients)} recipients`} />
          <CardBody>{c ? <CampaignFunnel c={c} /> : <Skeleton className="h-48" />}</CardBody>
        </Card>
        <Card>
          <CardHeader title="Details" />
          <CardBody>
            {c ? (
              <dl className="grid grid-cols-2 gap-y-3 text-sm">
                <dt className="text-muted">Type</dt>
                <dd>{humanize(c.campaign_type ?? "one_time")}</dd>
                <dt className="text-muted">Language</dt>
                <dd>{c.template_language ?? c.message_template?.language ?? "—"}</dd>
                <dt className="text-muted">Scheduled for</dt>
                <dd>{formatDate(c.scheduled_at, true)}</dd>
                <dt className="text-muted">Started</dt>
                <dd>{formatDate(c.started_at, true)}</dd>
                <dt className="text-muted">Completed</dt>
                <dd>{formatDate(c.completed_at, true)}</dd>
                <dt className="text-muted">Skipped</dt>
                <dd>{formatNumber(c.skipped_count)}</dd>
              </dl>
            ) : (
              <Skeleton className="h-40" />
            )}
          </CardBody>
        </Card>
      </div>

      <h2 className="mb-3 text-lg font-semibold">Recipients</h2>
      <DataTable<CampaignRecipient>
        rows={recipients.items}
        rowKey={(r) => r.id}
        loading={recipients.isLoading}
        fetching={recipients.isFetching}
        error={recipients.error}
        onRetry={() => recipients.refetch()}
        pagination={recipients.pagination}
        onPageChange={recipients.setPage}
        search={recipients.search}
        onSearch={recipients.setSearch}
        searchPlaceholder="Search recipients"
        toolbar={
          <Select value={status} onChange={(e) => setStatus(e.target.value)} className="h-9 w-36" aria-label="Recipient status">
            <option value="">All statuses</option>
            {["queued", "sent", "delivered", "read", "replied", "failed", "skipped"].map((s) => (
              <option key={s} value={s}>
                {humanize(s)}
              </option>
            ))}
          </Select>
        }
        empty={{ title: "No recipients yet", description: "Recipients appear once the campaign starts sending." }}
        columns={[
          {
            key: "name",
            header: "Contact",
            cell: (r) => (
              <span>
                <span className="block font-medium">{r.contact_name ?? "—"}</span>
                <span className="text-xs text-muted tabular-nums">{r.phone}</span>
              </span>
            ),
          },
          { key: "status", header: "Status", cell: (r) => <StatusBadge status={r.status} /> },
          { key: "sent_at", header: "Sent", hideOnMobile: true, cell: (r) => <span className="text-muted">{formatDate(r.sent_at, true)}</span> },
          { key: "read_at", header: "Read", hideOnMobile: true, cell: (r) => <span className="text-muted">{formatDate(r.read_at, true)}</span> },
          {
            key: "error",
            header: "Note",
            cell: (r) =>
              r.status === "failed" ? (
                <span className="flex items-center gap-2">
                  <span className="max-w-[220px] truncate text-xs text-danger">{r.error ?? "Failed"}</span>
                  <Button variant="ghost" size="sm" onClick={() => resendOne.mutate(r.contact_id)}>
                    Retry
                  </Button>
                </span>
              ) : null,
          },
        ]}
      />

      <Dialog
        open={scheduling}
        onClose={() => setScheduling(false)}
        title="Schedule campaign"
        size="sm"
        footer={
          <>
            <Button variant="ghost" onClick={() => setScheduling(false)}>
              Cancel
            </Button>
            <Button disabled={!when} loading={schedule.isPending} onClick={() => schedule.mutate(undefined)}>
              Schedule
            </Button>
          </>
        }
      >
        <Field label="Send at" hint={`Your time zone: ${Intl.DateTimeFormat().resolvedOptions().timeZone}`}>
          <Input type="datetime-local" value={when} onChange={(e) => setWhen(e.target.value)} />
        </Field>
      </Dialog>
    </>
  )
}
