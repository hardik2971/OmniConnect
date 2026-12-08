"use client"

import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { CalendarClock, Download, Pencil, Plus, Trash2 } from "lucide-react"
import { toast } from "sonner"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Switch } from "@/components/ui/switch"
import { Skeleton, SkeletonRows } from "@/components/ui/skeleton"
import { ChartCard } from "@/components/shared/charts"
import { ResourceFormDialog } from "@/components/shared/resource-form"
import { StatCard } from "@/components/shared/stat-card"
import { SubNav } from "@/components/shared/sub-nav"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { confirm } from "@/components/shared/confirm"
import type { AnalyticsReportSchedule, ChartPoint, ReportScheduleBody } from "@/api/analytics.api"
import { useMutate } from "@/hooks/use-mutate"
import { errorMessage } from "@/lib/http"
import { downloadBlob, formatDate, formatDuration, formatNumber, formatPercent, humanize } from "@/lib/utils"

export function AnalyticsNav() {
  return (
    <SubNav
      className="mb-6"
      items={[
        { label: "Inbox", href: "/analytics/inbox" },
        { label: "WhatsApp calls", href: "/analytics/whatsapp-calls" },
      ]}
    />
  )
}

/** Picks a formatter from the metric's key: `*_seconds` → duration, `*_rate`/`*_percent` → %. */
export function formatterFor(key: string): (n: number) => string {
  if (/seconds|duration|_time/.test(key)) return (n) => formatDuration(n)
  if (/rate|percent|pct/.test(key)) return (n) => formatPercent(n)
  return formatNumber
}

const TONES = ["primary", "accent", "info", "warning"] as const

export function OverviewGrid({ data, loading, labels = {}, count = 8 }: { data?: Record<string, number>; loading?: boolean; labels?: Record<string, string>; count?: number }) {
  const entries = Object.entries(data ?? {}).filter(([, v]) => typeof v === "number")
  if (loading)
    return (
      <div className="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        {Array.from({ length: 4 }).map((_, i) => (
          <StatCard key={i} label="Loading" value={0} loading />
        ))}
      </div>
    )
  if (!entries.length) return null
  return (
    <div className="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
      {entries.slice(0, count).map(([k, v], i) => (
        <StatCard key={k} label={labels[k] ?? humanize(k)} value={v} format={formatterFor(k)} tone={TONES[i % TONES.length]} />
      ))}
    </div>
  )
}

export function ChartsGrid({ data, loading, labels = {} }: { data?: Record<string, ChartPoint[]>; loading?: boolean; labels?: Record<string, string> }) {
  if (loading)
    return (
      <div className="mb-6 grid gap-6 xl:grid-cols-2">
        <Skeleton className="h-80 rounded-[var(--radius-lg)]" />
        <Skeleton className="h-80 rounded-[var(--radius-lg)]" />
      </div>
    )
  const charts = Object.entries(data ?? {}).filter(([, rows]) => Array.isArray(rows))
  if (!charts.length) return null
  return (
    <div className="mb-6 grid gap-6 xl:grid-cols-2">
      {charts.map(([key, rows]) => {
        const sample = rows[0] ?? {}
        const xKey = "date" in sample ? "date" : (Object.keys(sample).find((k) => typeof sample[k] === "string") ?? "date")
        const series = Object.keys(sample)
          .filter((k) => k !== xKey && typeof sample[k] === "number")
          .map((k) => ({ key: k, label: humanize(k) }))
        const kind = /by_|distribution|breakdown|share/.test(key) && !("date" in sample) ? (series.length === 1 ? "pie" : "bar") : "area"
        return <ChartCard key={key} title={labels[key] ?? humanize(key)} data={rows} series={series} xKey={xKey} kind={kind} />
      })}
    </div>
  )
}

export function ExportButton({ fetcher, filename }: { fetcher: () => Promise<Blob>; filename: string }) {
  const [busy, setBusy] = useState(false)
  return (
    <Button
      variant="outline"
      loading={busy}
      onClick={async () => {
        setBusy(true)
        try {
          downloadBlob(await fetcher(), filename)
        } catch (e) {
          toast.error(errorMessage(e))
        } finally {
          setBusy(false)
        }
      }}
    >
      <Download /> Export CSV
    </Button>
  )
}

interface ScheduleApi {
  list: () => Promise<AnalyticsReportSchedule[]>
  create: (b: ReportScheduleBody) => Promise<unknown>
  update: (id: string, b: Partial<ReportScheduleBody>) => Promise<unknown>
  remove: (id: string) => Promise<unknown>
}

const SCHEDULE_FIELDS = [
  { name: "name", label: "Report name", placeholder: "Weekly team summary", full: true },
  {
    name: "frequency",
    label: "How often",
    type: "select" as const,
    required: true,
    options: [
      { value: "daily", label: "Every day" },
      { value: "weekly", label: "Every week" },
      { value: "monthly", label: "Every month" },
    ],
  },
  {
    name: "format",
    label: "Format",
    type: "select" as const,
    options: [
      { value: "csv", label: "CSV" },
      { value: "xlsx", label: "Excel" },
      { value: "pdf", label: "PDF" },
    ],
  },
  { name: "recipients", label: "Send to", type: "chips" as const, required: true, placeholder: "name@company.com, then Enter" },
  { name: "is_active", label: "Active", type: "switch" as const, defaultValue: true },
]

/** Emailed report schedules for an analytics area. */
export function ReportSchedulesCard({ api, queryKey }: { api: ScheduleApi; queryKey: readonly unknown[] }) {
  const q = useQuery({ queryKey, queryFn: api.list })
  const [editing, setEditing] = useState<AnalyticsReportSchedule | null>(null)
  const [creating, setCreating] = useState(false)
  const inv = { invalidate: [queryKey] }
  const create = useMutate((v: Record<string, unknown>) => api.create(v as unknown as ReportScheduleBody), { success: "Report scheduled", ...inv })
  const update = useMutate((v: { id: string; body: Partial<ReportScheduleBody> }) => api.update(v.id, v.body), { success: "Schedule saved", ...inv })
  const remove = useMutate((id: string) => api.remove(id), { success: "Schedule deleted", ...inv })
  const rows = q.data ?? []

  return (
    <Card>
      <CardHeader
        title="Scheduled reports"
        description="Email this report to your team on a regular schedule."
        action={
          <Button size="sm" onClick={() => setCreating(true)}>
            <Plus /> Schedule report
          </Button>
        }
      />
      <CardBody>
        {q.isLoading ? (
          <SkeletonRows rows={2} />
        ) : q.error ? (
          <ErrorState error={q.error} onRetry={() => q.refetch()} />
        ) : rows.length === 0 ? (
          <EmptyState compact icon={<CalendarClock />} title="No scheduled reports" description="Schedule one to land in your team's inbox automatically." />
        ) : (
          <ul className="divide-y divide-border">
            {rows.map((s) => (
              <li key={s.id} className="flex flex-col gap-2 py-3 sm:flex-row sm:items-center">
                <div className="min-w-0 flex-1">
                  <p className="flex items-center gap-2 text-sm font-medium">
                    {s.name || `${humanize(s.frequency)} report`}
                    <Badge tone="accent">{humanize(s.frequency)}</Badge>
                    {s.format && <Badge>{s.format.toUpperCase()}</Badge>}
                  </p>
                  <p className="truncate text-xs text-muted">
                    To {s.recipients.join(", ")}
                    {s.next_run_at ? `. Next on ${formatDate(s.next_run_at, true)}` : ""}
                  </p>
                </div>
                <div className="flex items-center gap-1">
                  <Switch label={`${s.is_active === false ? "Resume" : "Pause"} schedule`} checked={s.is_active !== false} onCheckedChange={(v) => update.mutate({ id: s.id, body: { is_active: v } })} />
                  <Button variant="ghost" size="icon-sm" aria-label="Edit schedule" onClick={() => setEditing(s)}>
                    <Pencil />
                  </Button>
                  <Button
                    variant="ghost"
                    size="icon-sm"
                    aria-label="Delete schedule"
                    onClick={async () => {
                      if (await confirm({ title: "Delete this scheduled report?", danger: true, confirmLabel: "Delete" })) remove.mutate(s.id)
                    }}
                  >
                    <Trash2 />
                  </Button>
                </div>
              </li>
            ))}
          </ul>
        )}
      </CardBody>
      <ResourceFormDialog open={creating} onClose={() => setCreating(false)} title="Schedule a report" fields={SCHEDULE_FIELDS} submitLabel="Schedule" onSubmit={(v) => create.mutateAsync(v)} />
      <ResourceFormDialog
        open={!!editing}
        onClose={() => setEditing(null)}
        title="Edit scheduled report"
        fields={SCHEDULE_FIELDS}
        initial={editing as unknown as Record<string, unknown>}
        onSubmit={(v) => update.mutateAsync({ id: editing!.id, body: v as Partial<ReportScheduleBody> })}
      />
    </Card>
  )
}
