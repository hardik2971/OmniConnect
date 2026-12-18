"use client"

import { Suspense, useEffect, useState } from "react"
import { useRouter, useSearchParams } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { Download, Mic, PhoneCall as PhoneCallIcon, PhoneIncoming, PhoneOutgoing, Play, Trash2 } from "lucide-react"
import { toast } from "sonner"
import { phoneCallsApi, type PhoneCall } from "@/api/phone.api"
import { CallsNav } from "@/components/calling/calls-nav"
import { ClickToCallDialog, useCanPhoneCall } from "@/components/calling/click-to-call-dialog"
import { Transcript } from "@/components/calling/transcript"
import { DataTable } from "@/components/shared/data-table"
import { ExportButton } from "@/components/shared/export-button"
import { PageHeader } from "@/components/shared/page-header"
import { ErrorState } from "@/components/shared/states"
import { confirm } from "@/components/shared/confirm"
import { Badge, StatusBadge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Select } from "@/components/ui/input"
import { SkeletonRows } from "@/components/ui/skeleton"
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import { errorMessage } from "@/lib/http"
import { T, useT } from "@/lib/i18n"
import { cn, downloadBlob, formatDate, formatDuration, formatTime, humanize } from "@/lib/utils"
import { useAuthStore } from "@/store/auth-store"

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
  ended_here: "Ended from the live calls page",
  flow_loop: "The voice flow went round in circles",
}

const VOICEMAIL_STATES: Record<string, string> = {
  recording: "Recording. You can play it once the call has ended.",
  absent: "No message was left.",
  failed: "Twilio couldn't record the message.",
  deleted: "The voicemail was deleted.",
}

/** The steps of the voice flow the call went through, with the keys pressed and the words heard. */
function FlowPath({ call }: { call: PhoneCall }) {
  const t = useT()
  if (!call.path?.length) return null
  return (
    <section>
      <h3 className="mb-2 font-sans text-sm font-semibold">
        <T>Path through the voice flow</T>
        {call.digits ? <span className="ml-2 font-normal text-muted">{t("Keys pressed")}: <span className="tabular-nums">{call.digits}</span></span> : null}
      </h3>
      <ol className="space-y-1.5 border-l border-border pl-4 text-sm">
        {call.path.map((p, i) => (
          <li key={i} className="relative">
            <span className="absolute -left-[21px] top-1.5 size-2.5 rounded-full bg-primary" aria-hidden />
            <span className="font-medium">{p.label}</span>
            {p.input !== null && <span className="ml-2 rounded bg-surface-2 px-1.5 py-0.5 text-xs tabular-nums">{p.type === "voice_speech" ? `“${p.input}”` : p.input}</span>}
            {p.result && <span className="ml-2 text-xs text-muted">{t(humanize(p.result))}</span>}
            {p.at && <span className="ml-2 text-xs text-muted">{formatTime(p.at)}</span>}
          </li>
        ))}
      </ol>
    </section>
  )
}

const RECORDING_STATES: Record<string, string> = {
  recording: "Recording. You can play it once the call has ended.",
  absent: "Nothing was recorded: nobody spoke.",
  failed: "Twilio couldn't record this call.",
  deleted: "The recording was deleted.",
}

/** Plays the call's recording (or the voicemail left in a voice flow). The sound comes through our API; Twilio's address is never shown. */
function CallRecording({ call, voicemail = false }: { call: PhoneCall; voicemail?: boolean }) {
  const t = useT()
  const roles = useAuthStore((s) => s.roles)
  const isAdmin = roles.includes("owner") || roles.includes("administrator")
  const [audio, setAudio] = useState<{ blob: Blob; url: string } | null>(null)
  const [loading, setLoading] = useState(false)
  useEffect(() => () => { if (audio) URL.revokeObjectURL(audio.url) }, [audio])
  const remove = useMutate(() => (voicemail ? phoneCallsApi.deleteVoicemail(call.id) : phoneCallsApi.deleteRecording(call.id)), {
    success: voicemail ? "Voicemail deleted" : "Recording deleted",
    invalidate: [["phone", "call", call.id], ["phone", "calls"]],
    onSuccess: () => setAudio(null),
  })
  const rec = voicemail ? call.voicemail : call.recording
  if (!rec) return null

  const load = async (): Promise<Blob | null> => {
    if (audio) return audio.blob
    setLoading(true)
    try {
      const blob = await (voicemail ? phoneCallsApi.voicemail(call.id) : phoneCallsApi.recording(call.id))
      setAudio({ blob, url: URL.createObjectURL(blob) })
      return blob
    } catch (e) {
      toast.error(errorMessage(e, t("The recording could not be loaded.")))
      return null
    } finally {
      setLoading(false)
    }
  }
  const file = `${voicemail ? "voicemail" : "call"}-${call.created_at.slice(0, 10)}.mp3`

  return (
    <section>
      <h3 className="mb-2 flex items-center gap-1.5 font-sans text-sm font-semibold">
        <Mic className="size-4 text-muted" aria-hidden />
        <T>{voicemail ? "Voicemail" : "Recording"}</T>
        {rec.status === "completed" && rec.seconds ? <span className="font-normal tabular-nums text-muted">{formatDuration(rec.seconds)}</span> : null}
      </h3>
      {rec.status !== "completed" ? (
        <p className="text-sm text-muted">{t((voicemail ? VOICEMAIL_STATES : RECORDING_STATES)[rec.status] ?? humanize(rec.status))}</p>
      ) : (
        <div className="space-y-2.5">
          {audio ? (
            <audio controls autoPlay src={audio.url} className="w-full" aria-label={t(voicemail ? "Voicemail" : "Recording")} />
          ) : (
            <Button variant="outline" size="sm" loading={loading} onClick={() => void load()}>
              {!loading && <Play />} {voicemail ? "Play voicemail" : "Play recording"}
            </Button>
          )}
          <div className="flex flex-wrap gap-2">
            <Button variant="ghost" size="sm" disabled={loading} onClick={async () => { const b = await load(); if (b) downloadBlob(b, file) }}>
              <Download /> Download
            </Button>
            {isAdmin && (
              <Button
                variant="ghost"
                size="sm"
                loading={remove.isPending}
                onClick={async () => {
                  if (await confirm({ title: t(voicemail ? "Delete this voicemail?" : "Delete this recording?"), description: call.provider === "exotel" ? "It is deleted here. Exotel has no way to delete it from here: remove it in the Exotel dashboard if needed. This can't be undone." : "It is deleted here and in your Twilio account. This can't be undone.", danger: true, confirmLabel: "Delete" })) remove.mutate()
                }}
              >
                {!remove.isPending && <Trash2 />} {voicemail ? "Delete voicemail" : "Delete recording"}
              </Button>
            )}
          </div>
        </div>
      )}
    </section>
  )
}
export function PhoneCallDialog({ id, onClose }: { id: string; onClose: () => void }) {
  const t = useT()
  const q = useQuery({ queryKey: ["phone", "call", id], queryFn: () => phoneCallsApi.get(id), refetchInterval: (s) => (s.state.data && isLiveCall(s.state.data) ? 3000 : false) })
  const c = q.data
  const rows: [string, React.ReactNode][] = c
    ? [
        ["Direction", <T key="d">{c.direction === "inbound" ? "Incoming" : "Outgoing"}</T>],
        ["Status", <StatusBadge key="s" status={c.status} />],
        ...(c.flow ? [["Voice flow", c.flow.name] as [string, React.ReactNode]] : []),
        ...(c.agent ? [["Teammate", c.agent.name] as [string, React.ReactNode]] : c.provider === "exotel" ? [] : [["Voice bot", c.voice_bot?.name ?? "—"] as [string, React.ReactNode]]),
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
          <CallRecording call={c} />
          <CallRecording call={c} voicemail />
          <FlowPath call={c} />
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
            <ExportButton
              filename="phone-calls"
              fetcher={() => phoneCallsApi.export({ direction: direction || undefined, status: status || undefined, voice_campaign_id: campaignId, search: list.search || undefined })}
            />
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
          { key: "bot", header: "Voice bot or teammate", hideOnMobile: true, cell: (c) => c.voice_bot?.name ?? c.agent?.name ?? <span className="text-muted">—</span> },
          { key: "length", header: "Length", hideOnMobile: true, cell: (c) => <span className="tabular-nums">{c.duration_seconds ? formatDuration(c.duration_seconds) : "—"}</span> },
          { key: "at", header: "When", hideOnMobile: true, cell: (c) => <span className="text-muted">{formatDate(c.created_at, true)}</span> },
        ]}
      />
      {open && <PhoneCallDialog id={open} onClose={() => setOpen(null)} />}
    </>
  )
}

/** Opens the call named in the link (?call=…), as notifications such as "New voicemail" point to. */
function CallFromLink() {
  const params = useSearchParams()
  const router = useRouter()
  const id = params.get("call")
  if (!id) return null
  return <PhoneCallDialog id={id} onClose={() => router.replace("/calling/phone")} />
}

export function PhoneCallsView() {
  const canCall = useCanPhoneCall()
  const [calling, setCalling] = useState(false)
  return (
    <>
      <PageHeader
        title="Phone calls"
        description="Normal phone calls that your voice bots took or made, with what was said."
        actions={
          canCall ? (
            <Button onClick={() => setCalling(true)}>
              <PhoneCallIcon /> Call from your phone
            </Button>
          ) : undefined
        }
      />
      {calling && <ClickToCallDialog onClose={() => setCalling(false)} />}
      <CallsNav />
      <PhoneCallsTable />
      <Suspense fallback={null}>
        <CallFromLink />
      </Suspense>
    </>
  )
}
