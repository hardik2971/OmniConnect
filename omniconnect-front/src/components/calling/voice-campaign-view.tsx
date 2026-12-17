"use client"

import { useState } from "react"
import Link from "next/link"
import { useRouter, useSearchParams } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { CircleX, Copy, Pause, Play, Trash2 } from "lucide-react"
import { voiceCampaignsApi, type VoiceCampaignPerson } from "@/api/phone.api"
import { doneCount } from "@/components/calling/voice-campaigns-view"
import { dayNames } from "@/components/calling/new-voice-campaign-view"
import { ChartCard } from "@/components/shared/charts"
import { confirm } from "@/components/shared/confirm"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { StatCard } from "@/components/shared/stat-card"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { StatusBadge } from "@/components/ui/badge"
import { Button, buttonClass } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Select } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import { T, useI18n, useT } from "@/lib/i18n"
import { formatDate, formatNumber, humanize } from "@/lib/utils"

const RESULTS = ["waiting", "calling", "answered", "voicemail", "no_answer", "busy", "failed", "skipped"]

export function VoiceCampaignView() {
  const t = useT()
  const language = useI18n((s) => s.language)
  const router = useRouter()
  const id = useSearchParams().get("id") ?? ""
  const [status, setStatus] = useState("")
  const q = useQuery({ queryKey: ["voice-campaigns", id], queryFn: () => voiceCampaignsApi.get(id), enabled: !!id, refetchInterval: (s) => (["running", "scheduled"].includes(s.state.data?.status ?? "") ? 5000 : false) })
  const c = q.data
  const people = useList<VoiceCampaignPerson>(["voice-campaigns", id, "people"], (p) => voiceCampaignsApi.people(id, { ...p, search: undefined }), { enabled: !!id, filters: { status: status || undefined }, pollWhile: () => c?.status === "running" })
  const inv = { invalidate: [["voice-campaigns"]] }
  const move = useMutate((to: "pause" | "resume" | "cancel") => voiceCampaignsApi.move(id, to), inv)
  const remove = useMutate(() => voiceCampaignsApi.remove(id), { success: "Deleted. The calls stay in the call list.", onSuccess: () => router.replace("/calling/voice-campaigns"), invalidate: [["voice-campaigns", "list"]] })

  if (!id) return <EmptyState title="No campaign chosen" description="Open one from the list." />
  if (q.error) return <ErrorState error={q.error} onRetry={() => q.refetch()} />
  if (!c) return <Skeleton className="h-96" />
  const open = ["running", "scheduled", "paused"].includes(c.status)
  const facts: [string, React.ReactNode][] = [
    ["Voice bot", c.voice_bot_name ?? "—"],
    ["Calls from", c.phone_number ?? "—"],
    ["Hours", `${c.call_from.slice(0, 5)}–${c.call_to.slice(0, 5)} (${c.timezone})`],
    ["Days", c.call_days.length === 7 ? t("Every day") : c.call_days.map((d) => dayNames(language)[d - 1]).join(", ")],
    ["Speed", t("{count} calls a minute", { count: c.calls_per_minute })],
    ["Tries", c.max_attempts > 1 ? t("{count}, {minutes} minutes apart", { count: c.max_attempts, minutes: c.retry_minutes }) : "1"],
    ["Starts", formatDate(c.started_at ?? c.scheduled_at ?? c.created_at, true)],
    ...(c.finished_at ? [["Ended", formatDate(c.finished_at, true)] as [string, React.ReactNode]] : []),
  ]
  // From the counts the campaign already has: how far people got, and how the finished calls ended.
  const funnel = [
    { step: t("People"), people: c.people_count },
    { step: t("Called"), people: Math.max(0, c.people_count - c.results.waiting - c.results.skipped) },
    { step: t("Calls finished"), people: doneCount(c) - c.results.skipped },
    { step: t("Answered"), people: c.results.answered },
  ]
  const endings = (["answered", "voicemail", "no_answer", "busy", "failed"] as const).map((k) => ({ result: t(humanize(k)), calls: c.results[k] })).filter((x) => x.calls > 0)
  const texts: [string, string | null][] = [["First sentence", c.opening], ["Goal", c.goal], ["Text for voicemail", c.voicemail_text]]
  return (
    <>
      <PageHeader
        back="/calling/voice-campaigns"
        title={c.name}
        actions={
          <>
            <StatusBadge status={c.status} />
            <Link href={`/calling/voice-campaigns/new?from=${c.id}`} className={buttonClass("outline", "sm")}>
              <Copy /> <T>Duplicate</T>
            </Link>
            {["running", "scheduled"].includes(c.status) && (
              <Button variant="outline" size="sm" loading={move.isPending} onClick={() => move.mutate("pause")}>
                <Pause /> Pause
              </Button>
            )}
            {c.status === "paused" && (
              <Button size="sm" loading={move.isPending} onClick={() => move.mutate("resume")}>
                <Play /> Go on
              </Button>
            )}
            {open ? (
              <Button
                variant="outline"
                size="sm"
                disabled={move.isPending}
                onClick={async () => {
                  if (await confirm({ title: t("Stop {name}?", { name: c.name }), description: "Nobody else is called. This can't be undone.", danger: true, confirmLabel: "Stop campaign" })) move.mutate("cancel")
                }}
              >
                <CircleX /> Stop campaign
              </Button>
            ) : (
              <Button
                variant="outline"
                size="sm"
                loading={remove.isPending}
                onClick={async () => {
                  if (await confirm({ title: t("Delete {name}?", { name: c.name }), description: "The calls stay in the call list.", danger: true, confirmLabel: "Delete" })) remove.mutate(undefined)
                }}
              >
                <Trash2 /> Delete
              </Button>
            )}
          </>
        }
      />
      {c.last_error && (
        <p role="alert" className="mb-6 rounded-lg bg-danger-soft p-3 text-sm text-danger">
          {t(c.last_error)}
        </p>
      )}
      <div className="mb-6 grid grid-cols-2 gap-4 xl:grid-cols-4">
        <StatCard label="People" value={c.people_count} />
        <StatCard label="Calls finished" value={doneCount(c)} tone="info" />
        <StatCard label="Answered" value={c.results.answered} tone="primary" />
        <StatCard label="Voicemail" value={c.results.voicemail} tone="accent" />
      </div>
      {c.started_at && (
        <div className="mb-6 grid grid-cols-1 gap-6 xl:grid-cols-2">
          <ChartCard title="From list to answer" description="How many people got to each step." data={funnel} xKey="step" kind="bar" series={[{ key: "people", label: t("People") }]} height={220} />
          <ChartCard title="How the calls ended" description="Only people whose calls are over." data={endings} xKey="result" kind="pie" series={[{ key: "calls", label: t("Calls") }]} height={220} />
        </div>
      )}
      <div className="grid grid-cols-1 gap-6 xl:grid-cols-[minmax(0,1fr)_340px]">
        <div className="min-w-0">
          <DataTable<VoiceCampaignPerson>
            rows={people.items}
            rowKey={(p) => p.id}
            loading={people.isLoading}
            error={people.error}
            onRetry={() => people.refetch()}
            pagination={people.pagination}
            onPageChange={people.setPage}
            toolbar={
              <Select aria-label="Result" value={status} onChange={(e) => setStatus(e.target.value)} className="h-9 w-44">
                <option value="">Any result</option>
                {RESULTS.map((s) => (
                  <option key={s} value={s}>
                    {`${t(humanize(s))} (${formatNumber(c.results[s as keyof typeof c.results])})`}
                  </option>
                ))}
              </Select>
            }
            empty={{ title: c.started_at ? "Nobody here" : "Not started yet", description: c.started_at ? undefined : "The people are listed as soon as the campaign starts." }}
            columns={[
              {
                key: "contact",
                header: "Contact",
                cell: (p) => (
                  <div className="min-w-0">
                    <p className="truncate font-medium">{p.contact?.name ?? t("Deleted contact")}</p>
                    <p className="text-xs text-muted tabular-nums">{p.contact?.phone}</p>
                  </div>
                ),
              },
              {
                key: "status",
                header: "Result",
                cell: (p) => (
                  <>
                    <StatusBadge status={p.status} />
                    {p.error && <p className="mt-1 max-w-xs text-xs text-muted">{t(p.error)}</p>}
                  </>
                ),
              },
              { key: "attempts", header: "Tries", hideOnMobile: true, cell: (p) => <span className="tabular-nums">{p.attempts}</span> },
              { key: "next", header: "Next try", hideOnMobile: true, cell: (p) => <span className="text-muted">{p.status === "waiting" && p.next_attempt_at ? formatDate(p.next_attempt_at, true) : "—"}</span> },
            ]}
          />
        </div>
        <Card className="self-start">
          <CardHeader title="How it calls" />
          <CardBody className="space-y-5">
            <dl className="grid grid-cols-[100px_1fr] gap-y-2.5 text-sm">
              {facts.map(([label, value]) => (
                <div key={label} className="contents">
                  <dt className="text-muted">
                    <T>{label}</T>
                  </dt>
                  <dd className="min-w-0 break-words">{value}</dd>
                </div>
              ))}
            </dl>
            {texts.map(
              ([label, text]) =>
                text && (
                  <div key={label} className="text-sm">
                    <p className="mb-1 text-muted">
                      <T>{label}</T>
                    </p>
                    <p className="whitespace-pre-wrap break-words">{text}</p>
                  </div>
                ),
            )}
          </CardBody>
        </Card>
      </div>
    </>
  )
}
