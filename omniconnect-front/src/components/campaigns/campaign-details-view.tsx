"use client"

import { useState } from "react"
import { useSearchParams } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { CalendarClock, CalendarX, RotateCw, Send } from "lucide-react"
import { campaignsApi } from "@/api/campaigns.api"
import { messageTemplatesApi } from "@/api/templates.api"
import { WhatsAppPreview } from "@/components/templates/whatsapp-preview"
import { Button } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input } from "@/components/ui/input"
import { StatusBadge } from "@/components/ui/badge"
import { Progress } from "@/components/ui/progress"
import { Tabs } from "@/components/ui/tabs"
import { Skeleton } from "@/components/ui/skeleton"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { ErrorState } from "@/components/shared/states"
import { confirm } from "@/components/shared/confirm"
import { CampaignFunnel, CampaignStatusBadge, audienceLabel } from "@/components/campaigns/campaign-stats"
import { CopyButton } from "@/components/shared/copy-button"
import { channelMeta, reasonLabel } from "@/components/campaigns/campaign-channels"
import { exampleText } from "@/components/campaigns/message-composer"
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import { browserTimezone } from "@/lib/timezones"
import { cn, formatDate, formatNumber, humanize } from "@/lib/utils"
import type { Campaign, CampaignRecipient } from "@/types/models"

/** Per channel of a campaign on several channels: who it reached, and who was passed on. */
function ChannelBreakdown({ c }: { c: Campaign }) {
  const stats = new Map((c.channel_stats?.channels ?? []).map((s) => [s.key, s]))
  return (
    <Card className="mb-6">
      <CardHeader
        title="By channel"
        description={`Tried in this order. ${formatNumber(c.channel_stats?.via_fallback ?? 0)} reached through a fallback channel.`}
      />
      <CardBody className="overflow-x-auto p-0">
        <table className="w-full text-sm">
          <thead className="text-left text-xs text-muted">
            <tr className="border-b border-border">
              <th className="px-4 py-2 font-medium">Channel</th>
              <th className="px-4 py-2 text-right font-medium">Sent</th>
              <th className="px-4 py-2 text-right font-medium">Delivered</th>
              <th className="px-4 py-2 text-right font-medium">Read</th>
              <th className="px-4 py-2 text-right font-medium">Failed</th>
              <th className="px-4 py-2 text-right font-medium">Skipped</th>
            </tr>
          </thead>
          <tbody>
            {(c.channels ?? []).map((ch, i) => {
              const s = stats.get(ch.key)
              const { label, icon: Icon } = channelMeta(ch.channel)
              return (
                <tr key={ch.key} className="border-b border-border last:border-0">
                  <td className="px-4 py-2.5">
                    <span className="flex items-center gap-2">
                      <span className="w-4 text-xs tabular-nums text-muted">{i + 1}</span>
                      <Icon className="size-4 text-muted" />
                      <span className="font-medium">{ch.name ?? "Removed channel"}</span>
                      <span className="text-xs text-muted">{label}</span>
                      {!ch.available && <span className="text-xs text-warning">{reasonLabel(ch.reason)}</span>}
                    </span>
                  </td>
                  {(["sent", "delivered", "read", "failed", "skipped"] as const).map((k) => (
                    <td key={k} className="px-4 py-2.5 text-right font-display tabular-nums">
                      {formatNumber(s?.[k] ?? 0)}
                    </td>
                  ))}
                </tr>
              )
            })}
          </tbody>
        </table>
      </CardBody>
    </Card>
  )
}

/** The channels a recipient's message went through, as one line. */
function attemptsNote(r: CampaignRecipient, names: Map<string, string>): string | null {
  const passed = (r.attempts ?? []).filter((a) => a.outcome !== "sent")
  if (!passed.length) return null
  return passed.map((a) => `${names.get(a.channel ?? "") ?? channelMeta(a.channel_type).label}: ${a.reason ? reasonLabel(a.reason) : (a.error_message ?? "failed")}`).join("; ")
}

export function CampaignDetailsView() {
  const id = useSearchParams().get("id") ?? ""
  const [group, setGroup] = useState<"sent" | "not_sent">("sent")
  const [scheduling, setScheduling] = useState(false)
  const [when, setWhen] = useState("")
  const q = useQuery({
    queryKey: ["campaigns", id],
    queryFn: () => campaignsApi.get(id),
    enabled: !!id,
    refetchInterval: (query) => (query.state.data?.status === "sending" ? 5000 : false),
  })
  const templateId = q.data?.message_template_id
  const template = useQuery({ queryKey: ["templates", templateId], queryFn: () => messageTemplatesApi.get(templateId!), enabled: !!templateId })
  const recipients = useList<CampaignRecipient>(["campaigns", id, "recipients"], (p) => campaignsApi.recipients(id, p), {
    filters: { group },
    enabled: !!id,
  })
  const counts = (recipients.data as { counts?: { sent: number; not_sent: number } } | undefined)?.counts
  const inv = [["campaigns"]]
  const sendNow = useMutate(() => campaignsApi.sendNow(id), { success: "Campaign is sending", invalidate: inv })
  const unschedule = useMutate(() => campaignsApi.unschedule(id), { success: "Schedule cleared, campaign moved to drafts", invalidate: inv })
  const resendFailed = useMutate(() => campaignsApi.resendFailed(id), { success: "Retrying failed messages", invalidate: inv })
  const resendOne = useMutate((cid: string) => campaignsApi.resendRecipient(id, cid), { success: "Message re-sent", invalidate: inv })
  const schedule = useMutate(() => campaignsApi.schedule(id, { scheduled_at: new Date(when).toISOString(), timezone: browserTimezone() }), {
    success: "Campaign scheduled",
    invalidate: inv,
    onSuccess: () => setScheduling(false),
  })

  if (!id) return <ErrorState error={new Error("No campaign selected. Open one from the campaigns list.")} />
  if (q.error) return <ErrorState error={q.error} onRetry={() => q.refetch()} />
  const c = q.data
  const written = c?.reach_method === "session_message" ? (c.message_body ?? "") : null
  const total = c?.total_recipients ?? 0
  const handled = (c?.sent_count ?? 0) + (c?.failed_count ?? 0) + (c?.skipped_count ?? 0)
  const multi = (c?.channels?.length ?? 0) > 1 || (c?.channels?.[0]?.key ?? "whatsapp") !== "whatsapp"
  const names = new Map((c?.channels ?? []).map((ch) => [ch.key, ch.name ?? channelMeta(ch.channel).label]))

  return (
    <>
      <PageHeader
        back="/campaigns"
        title={q.isLoading ? <Skeleton className="h-8 w-64" /> : c?.name || "Untitled campaign"}
        description={c ? `${c.drip ? `Drip ${c.drip.name}` : written !== null ? "Written message" : `Template ${c.message_template?.name ?? "—"}`}, audience: ${audienceLabel(c)}` : undefined}
        actions={
          c && (
            <>
              <CampaignStatusBadge status={c.status} />
              {c.status === "scheduled" && (
                <Button variant="ghost" loading={unschedule.isPending} onClick={() => unschedule.mutate(undefined)}>
                  <CalendarX /> Unschedule
                </Button>
              )}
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

      {c?.status === "sending" && (
        <Card className="mb-6">
          <CardBody className="space-y-2">
            <p className="flex justify-between text-sm">
              <span className="font-medium">Sending now</span>
              <span className="text-muted tabular-nums">
                {formatNumber(Math.min(handled, total))} of {formatNumber(total)}
              </span>
            </p>
            <Progress value={total ? Math.min(100, (handled / total) * 100) : 0} />
          </CardBody>
        </Card>
      )}

      <div className={cn("mb-6 grid gap-6", templateId || written ? "lg:grid-cols-2 xl:grid-cols-[1.4fr_1fr_300px]" : "lg:grid-cols-[1.4fr_1fr]")}>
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
                <dd>{c.campaign_type === "drip" ? "Drip series" : "One-time broadcast"}</dd>
                <dt className="text-muted">Audience</dt>
                <dd>{audienceLabel(c)}</dd>
                <dt className="text-muted">Channels</dt>
                <dd>{(c.channels ?? []).map((ch) => ch.name ?? "Removed channel").join(", then ") || "WhatsApp"}</dd>
                {c.fallback_after_minutes ? (
                  <>
                    <dt className="text-muted">Undelivered after</dt>
                    <dd>{formatNumber(c.fallback_after_minutes)} minutes, next channel</dd>
                  </>
                ) : null}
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
                <dt className="text-muted">Link clicks</dt>
                <dd>{formatNumber(c.website_clicks ?? 0)}</dd>
              </dl>
            ) : (
              <Skeleton className="h-40" />
            )}
          </CardBody>
        </Card>
        {written && (
          <Card className="lg:max-xl:col-span-2">
            <CardHeader title="Message" description={`${formatNumber(written.length)} characters`} action={<CopyButton value={written} />} />
            <CardBody className="space-y-4">
              <p className="whitespace-pre-wrap break-words rounded-lg bg-surface-2 p-3 text-sm">{written}</p>
              <WhatsAppPreview components={[{ type: "BODY", text: exampleText(written, 0) }]} />
            </CardBody>
          </Card>
        )}
        {templateId && (
          <Card className="lg:max-xl:col-span-2">
            <CardHeader title="Message" />
            <CardBody>
              {template.isLoading ? (
                <Skeleton className="h-40" />
              ) : template.data ? (
                <WhatsAppPreview components={template.data.components} />
              ) : (
                <p className="text-sm text-muted">This template was deleted.</p>
              )}
            </CardBody>
          </Card>
        )}
      </div>

      {c && multi && <ChannelBreakdown c={c} />}

      <h2 className="mb-3 text-lg font-semibold">Recipients</h2>
      <DataTable<CampaignRecipient>
        rows={recipients.items}
        rowKey={(r) => r.contact_id}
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
          <Tabs<"sent" | "not_sent">
            size="sm"
            value={group}
            onChange={(g) => {
              setGroup(g)
              recipients.setPage(1)
            }}
            items={[
              { value: "sent", label: `Sent${counts ? ` (${formatNumber(counts.sent)})` : ""}` },
              { value: "not_sent", label: `Not sent${counts ? ` (${formatNumber(counts.not_sent)})` : ""}` },
            ]}
          />
        }
        empty={{
          title: group === "sent" ? "Nothing sent yet" : "Nothing pending or failed",
          description: group === "sent" ? "Recipients appear here as messages leave." : "Queued, skipped and failed recipients show up here.",
        }}
        columns={[
          {
            key: "name",
            header: "Contact",
            cell: (r) => (
              <span>
                <span className="block font-medium">{r.name ?? "—"}</span>
                <span className="text-xs text-muted tabular-nums">{r.wa_id ? `+${String(r.wa_id).replace(/^\+/, "")}` : (r.contact_no ?? "")}</span>
              </span>
            ),
          },
          ...(multi
            ? [
                {
                  key: "channel",
                  header: "Channel",
                  cell: (r: CampaignRecipient) => {
                    const { icon: Icon } = channelMeta(r.channel_type)
                    return (
                      <span className="flex items-center gap-1.5 text-[13px]">
                        <Icon className="size-3.5 text-muted" />
                        {names.get(r.channel ?? "") ?? channelMeta(r.channel_type).label}
                      </span>
                    )
                  },
                },
              ]
            : []),
          { key: "status", header: "Status", cell: (r) => <StatusBadge status={r.status} /> },
          { key: "sent_at", header: "Sent", hideOnMobile: true, cell: (r) => <span className="text-muted">{formatDate(r.sent_at, true)}</span> },
          { key: "read_at", header: "Read", hideOnMobile: true, cell: (r) => <span className="text-muted">{formatDate(r.read_at, true)}</span> },
          {
            key: "error",
            header: "Note",
            cell: (r) =>
              r.status === "failed" ? (
                <span className="flex items-center gap-2">
                  <span className="max-w-[220px] truncate text-xs text-danger" title={r.error_message ?? undefined}>
                    {r.error_message ?? "Failed"}
                  </span>
                  <Button variant="ghost" size="sm" onClick={() => resendOne.mutate(r.contact_id)}>
                    Retry
                  </Button>
                </span>
              ) : r.status === "skipped" ? (
                <span className="text-xs text-muted" title={attemptsNote(r, names) ?? undefined}>
                  {r.skip_reason === "window_closed" ? "Didn't write in the last 24 hours" : reasonLabel(r.skip_reason) || humanize(r.skip_reason ?? "skipped")}
                </span>
              ) : attemptsNote(r, names) ? (
                <span className="block max-w-[260px] truncate text-xs text-muted" title={attemptsNote(r, names) ?? undefined}>
                  Fallback. {attemptsNote(r, names)}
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
        <Field label="Send at" hint={`Your time zone: ${browserTimezone()}`}>
          <Input type="datetime-local" value={when} onChange={(e) => setWhen(e.target.value)} />
        </Field>
      </Dialog>
    </>
  )
}
