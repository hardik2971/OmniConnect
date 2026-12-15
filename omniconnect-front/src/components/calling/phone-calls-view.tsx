"use client"

import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { PhoneIncoming, PhoneOutgoing } from "lucide-react"
import { phoneCallsApi, type PhoneCall } from "@/api/phone.api"
import { CallsNav } from "@/components/calling/calls-nav"
import { Transcript } from "@/components/calling/transcript"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { ErrorState } from "@/components/shared/states"
import { Badge, StatusBadge } from "@/components/ui/badge"
import { Dialog } from "@/components/ui/dialog"
import { Select } from "@/components/ui/input"
import { SkeletonRows } from "@/components/ui/skeleton"
import { useList } from "@/hooks/use-list"
import { T, useT } from "@/lib/i18n"
import { cn, formatDate, formatDuration, formatTime, humanize } from "@/lib/utils"

const STATUSES = ["in_progress", "completed", "voicemail", "no_answer", "busy", "failed"]
export const isLiveCall = (c: PhoneCall) => c.status === "calling" || c.status === "in_progress"

const ENDINGS: Record<string, string> = {
  goodbye: "They said goodbye",
  silence: "Nobody spoke any more",
  time_limit: "The longest call time was reached",
  transferred: "Connected with a colleague",
  transfer_missed: "Nobody was free to take over",
  opted_out: "Asked not to be called again",
  trouble: "The bot couldn't answer",
}

export function PhoneCallDialog({ id, onClose }: { id: string; onClose: () => void }) {
  const t = useT()
  const q = useQuery({ queryKey: ["phone", "call", id], queryFn: () => phoneCallsApi.get(id), refetchInterval: (s) => (s.state.data && isLiveCall(s.state.data) ? 3000 : false) })
  const c = q.data
  const rows: [string, React.ReactNode][] = c
    ? [
        ["Direction", <T key="d">{c.direction === "inbound" ? "Incoming" : "Outgoing"}</T>],
        ["Status", <StatusBadge key="s" status={c.status} />],
        ["Voice bot", c.voice_bot?.name ?? "—"],
        ...(c.campaign ? [["Voice campaign", c.campaign.name] as [string, React.ReactNode]] : []),
        ["Your number", c.line ? `${c.line.name} (${c.line.number})` : "—"],
        ["Started", formatDate(c.created_at, true)],
        ["Length", c.duration_seconds ? formatDuration(c.duration_seconds) : "—"],
        ["How it ended", c.end_reason ? t(ENDINGS[c.end_reason] ?? humanize(c.end_reason)) : "—"],
      ]
    : []
  return (
    <Dialog open onClose={onClose} title={c?.contact?.name ?? c?.number ?? "Phone call"} description={c?.contact ? c.number : undefined} size="lg">
      {q.isLoading ? (
        <SkeletonRows rows={5} />
      ) : q.error || !c ? (
        <ErrorState error={q.error} onRetry={() => q.refetch()} />
      ) : (
        <div className="space-y-5">
          <dl className="grid grid-cols-[130px_1fr] gap-y-2.5 text-sm">
            {rows.map(([label, value]) => (
              <div key={label} className="contents">
                <dt className="text-muted">
                  <T>{label}</T>
                </dt>
                <dd className="min-w-0 break-words">{value}</dd>
              </div>
            ))}
          </dl>
          {c.error && <p className="rounded-lg bg-danger-soft p-3 text-sm text-danger">{t(c.error)}</p>}
          {(c.answered_at || !!c.transcript?.length) && (
            <section>
              <h3 className="mb-2 font-sans text-sm font-semibold">
                <T>What was said</T>
              </h3>
              <Transcript lines={(c.transcript ?? []).map((l) => ({ ours: l.speaker === "bot", who: l.speaker === "bot" ? "Voice bot" : "Caller", text: l.text, time: formatTime(l.at) }))} />
            </section>
          )}
        </div>
      )}
    </Dialog>
  )
}

/** The calls of the voice bots; also used for one campaign. */
export function PhoneCallsTable({ campaignId }: { campaignId?: string }) {
  const t = useT()
  const [direction, setDirection] = useState("")
  const [status, setStatus] = useState("")
  const [open, setOpen] = useState<string | null>(null)
  const list = useList<PhoneCall>(["phone", "calls"], (p) => phoneCallsApi.list(p), {
    filters: { direction: direction || undefined, status: status || undefined, voice_campaign_id: campaignId },
    pollWhile: (rows) => rows.some(isLiveCall),
  })
  return (
    <>
      <DataTable<PhoneCall>
        rows={list.items}
        rowKey={(c) => c.id}
        loading={list.isLoading}
        error={list.error}
        onRetry={() => list.refetch()}
        pagination={list.pagination}
        onPageChange={list.setPage}
        search={list.search}
        onSearch={list.setSearch}
        searchPlaceholder="Search by name or number"
        onRowClick={(c) => setOpen(c.id)}
        toolbar={
          <>
            {!campaignId && (
              <Select aria-label="Direction" value={direction} onChange={(e) => setDirection(e.target.value)} className="h-9 w-36">
                <option value="">All calls</option>
                <option value="inbound">Incoming</option>
                <option value="outbound">Outgoing</option>
              </Select>
            )}
            <Select aria-label="Status" value={status} onChange={(e) => setStatus(e.target.value)} className="h-9 w-36">
              <option value="">Any status</option>
              {STATUSES.map((s) => (
                <option key={s} value={s}>
                  {humanize(s)}
                </option>
              ))}
            </Select>
          </>
        }
        empty={{ title: "No phone calls yet", description: "Calls your voice bots take or make are listed here, with what was said." }}
        columns={[
          {
            key: "who",
            header: "Caller",
            cell: (c) => (
              <span className="flex items-center gap-2.5">
                <span className={cn("flex size-8 shrink-0 items-center justify-center rounded-full", c.direction === "inbound" ? "bg-info-soft text-info" : "bg-accent-soft text-accent")}>
                  {c.direction === "inbound" ? <PhoneIncoming className="size-4" aria-label={t("Incoming")} /> : <PhoneOutgoing className="size-4" aria-label={t("Outgoing")} />}
                </span>
                <span className="min-w-0">
                  <span className="block truncate font-medium">{c.contact?.name ?? c.number}</span>
                  {c.contact && <span className="block truncate text-xs text-muted">{c.number}</span>}
                </span>
                {c.is_test && (
                  <Badge tone="info">
                    <T>Test</T>
                  </Badge>
                )}
              </span>
            ),
          },
          { key: "status", header: "Status", cell: (c) => <StatusBadge status={c.status} /> },
          { key: "bot", header: "Voice bot", hideOnMobile: true, cell: (c) => c.voice_bot?.name ?? <span className="text-muted">—</span> },
          { key: "length", header: "Length", hideOnMobile: true, cell: (c) => <span className="tabular-nums">{c.duration_seconds ? formatDuration(c.duration_seconds) : "—"}</span> },
          { key: "at", header: "When", hideOnMobile: true, cell: (c) => <span className="text-muted">{formatDate(c.created_at, true)}</span> },
        ]}
      />
      {open && <PhoneCallDialog id={open} onClose={() => setOpen(null)} />}
    </>
  )
}

export function PhoneCallsView() {
  return (
    <>
      <PageHeader title="Phone calls" description="Normal phone calls that your voice bots took or made, with what was said." />
      <CallsNav />
      <PhoneCallsTable />
    </>
  )
}
