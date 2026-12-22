"use client"

import { useMemo, useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { CalendarClock, Download, Pencil, Plus, Trash2 } from "lucide-react"
import { toast } from "sonner"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Select } from "@/components/ui/input"
import { Switch } from "@/components/ui/switch"
import { SkeletonRows } from "@/components/ui/skeleton"
import { ResourceFormDialog, type FieldDef } from "@/components/shared/resource-form"
import { StatCard } from "@/components/shared/stat-card"
import { SubNav } from "@/components/shared/sub-nav"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { confirm } from "@/components/shared/confirm"
import type { AnalyticsParams, AnalyticsReportSchedule, ReportScheduleBody } from "@/api/analytics.api"
import { useMutate } from "@/hooks/use-mutate"
import { errorMessage } from "@/lib/http"
import { translate, useT } from "@/lib/i18n"
import { browserTimezone, canonicalTimezone, timezoneOptions } from "@/lib/timezones"
import { downloadBlob, formatDate, formatDuration, formatNumber, formatPercent, humanize } from "@/lib/utils"
import { useAuthStore } from "@/store/auth-store"

export function AnalyticsNav() {
  return (
    <SubNav
      className="mb-6"
      items={[
        { label: "Inbox", href: "/analytics/inbox" },
        { label: "WhatsApp calls", href: "/analytics/whatsapp-calls" },
        { label: "Cart recovery", href: "/analytics/cart-recovery" },
      ]}
    />
  )
}

// ── Date range ───────────────────────────────────────────────────────────

export type AnalyticsRange = "today" | "7d" | "30d" | "90d"

const RANGE_DAYS: Record<AnalyticsRange, number> = { today: 1, "7d": 7, "30d": 30, "90d": 90 }

function ymd(d: Date) {
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}-${String(d.getDate()).padStart(2, "0")}`
}

/** Inclusive local-calendar range in the `from_date`/`to_date` shape the analytics API reads. */
export function rangeParams(r: AnalyticsRange): Required<Pick<AnalyticsParams, "from_date" | "to_date">> {
  const to = new Date()
  const from = new Date(to.getFullYear(), to.getMonth(), to.getDate() - (RANGE_DAYS[r] - 1))
  return { from_date: ymd(from), to_date: ymd(to) }
}

export function RangeSelect({ value, onChange }: { value: AnalyticsRange; onChange: (v: AnalyticsRange) => void }) {
  const t = useT()
  return (
    <Select aria-label={t("Date range")} value={value} onChange={(e) => onChange(e.target.value as AnalyticsRange)} className="h-9 w-40">
      <option value="today">Today</option>
      <option value="7d">Last 7 days</option>
      <option value="30d">Last 30 days</option>
      <option value="90d">Last 90 days</option>
    </Select>
  )
}

// ── KPIs ─────────────────────────────────────────────────────────────────

export type KpiFormat = "number" | "duration" | "percent"

export interface Kpi {
  key: string
  label: string
  format?: KpiFormat
  hint?: string
}

const FORMATTERS: Record<KpiFormat, (n: number) => string> = {
  number: formatNumber,
  duration: (n) => (n ? formatDuration(n) : "—"),
  percent: (n) => formatPercent(n),
}

const TONES = ["primary", "accent", "info", "warning"] as const

export function KpiGrid<T extends object>({ data, loading, kpis }: { data?: T; loading?: boolean; kpis: Kpi[] }) {
  const values = (data ?? {}) as Record<string, unknown>
  return (
    <div className="mb-6 grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
      {kpis.map((k, i) => {
        const raw = values[k.key]
        const n = typeof raw === "number" ? raw : Number(raw ?? 0)
        return (
          <StatCard
            key={k.key}
            label={k.label}
            hint={k.hint}
            value={Number.isFinite(n) ? n : 0}
            loading={loading}
            format={FORMATTERS[k.format ?? "number"]}
            tone={TONES[i % TONES.length]}
          />
        )
      })}
    </div>
  )
}

/** Turns an object of counters (`{sent: 3, read: 1}`) into chart rows (`[{name:"Sent", value:3}]`), dropping zeros. */
export function toSlices(obj: Record<string, number> | undefined | null, labels: Record<string, string> = {}) {
  return Object.entries(obj ?? {})
    .filter(([, v]) => typeof v === "number" && v > 0)
    .map(([k, v]) => ({ name: translate(labels[k] ?? humanize(k)), value: v }))
}

/** Rows to chart, or [] when nothing happened in the period (so the chart shows its empty state). */
export function nonEmpty<T extends object>(rows: T[] | undefined | null): T[] {
  const list = Array.isArray(rows) ? rows : []
  return list.some((r) => Object.values(r).some((v) => typeof v === "number" && v !== 0)) ? list : []
}

// ── CSV export ───────────────────────────────────────────────────────────

export function ExportMenu<K extends string>({
  options,
  fetcher,
  filename,
}: {
  options: { value: K; label: string }[]
  fetcher: (type: K) => Promise<Blob>
  filename: (type: K) => string
}) {
  const [type, setType] = useState<K>(options[0].value)
  const [busy, setBusy] = useState(false)
  const t = useT()
  return (
    <div className="flex items-center gap-2">
      <Select aria-label={t("What to export")} value={type} onChange={(e) => setType(e.target.value as K)} className="h-9 w-48">
        {options.map((o) => (
          <option key={o.value} value={o.value}>
            {o.label}
          </option>
        ))}
      </Select>
      <Button
        variant="outline"
        loading={busy}
        onClick={async () => {
          setBusy(true)
          try {
            downloadBlob(await fetcher(type), filename(type))
          } catch (e) {
            toast.error(errorMessage(e))
          } finally {
            setBusy(false)
          }
        }}
      >
        <Download /> Export CSV
      </Button>
    </div>
  )
}

// ── Weekly report schedules ──────────────────────────────────────────────

interface ScheduleApi {
  list: () => Promise<AnalyticsReportSchedule[]>
  create: (b: ReportScheduleBody) => Promise<unknown>
  update: (id: string, b: Partial<ReportScheduleBody>) => Promise<unknown>
  remove: (id: string) => Promise<unknown>
}

const WEEKDAYS = ["monday", "tuesday", "wednesday", "thursday", "friday", "saturday", "sunday"] as const

function scheduleFields(timezone: string): FieldDef[] {
  return [
    { name: "report_day", label: "Send every", type: "select", required: true, options: WEEKDAYS.map((d) => ({ value: d, label: humanize(d) })), defaultValue: "monday" },
    { name: "send_time", label: "At", type: "time", required: true, defaultValue: "09:00", hint: "Covers the 7 days before the send date." },
    { name: "timezone", label: "Timezone", type: "select", required: true, options: timezoneOptions(timezone), defaultValue: timezone, full: true },
    { name: "recipients", label: "Send to", type: "chips", required: true, placeholder: "name@example.com, then Enter" },
    { name: "is_active", label: "Active", type: "switch", defaultValue: true },
  ]
}

function toBody(v: Record<string, unknown>): ReportScheduleBody {
  return {
    report_day: v.report_day as ReportScheduleBody["report_day"],
    send_time: String(v.send_time ?? "09:00").slice(0, 5),
    timezone: String(v.timezone),
    recipients: Array.isArray(v.recipients) ? (v.recipients as string[]) : [],
    is_active: Boolean(v.is_active),
  }
}

/** E-mailed weekly report schedules for an analytics area. */
export function ReportSchedulesCard({ api, queryKey }: { api: ScheduleApi; queryKey: readonly unknown[] }) {
  const businessTz = useAuthStore((s) => s.business?.timezone)
  const defaultTz = canonicalTimezone(businessTz) ?? browserTimezone()
  const fields = useMemo(() => scheduleFields(defaultTz), [defaultTz])
  const q = useQuery({ queryKey, queryFn: api.list })
  const [editing, setEditing] = useState<AnalyticsReportSchedule | null>(null)
  const [creating, setCreating] = useState(false)
  const inv = { invalidate: [queryKey] }
  const create = useMutate((v: ReportScheduleBody) => api.create(v), { success: "Report scheduled", ...inv })
  const update = useMutate((v: { id: string; body: Partial<ReportScheduleBody> }) => api.update(v.id, v.body), { success: "Schedule saved", ...inv })
  const remove = useMutate((id: string) => api.remove(id), { success: "Schedule deleted", ...inv })
  const rows = Array.isArray(q.data) ? q.data : []
  const t = useT()
  const editFields = useMemo(() => (editing ? scheduleFields(editing.timezone) : fields), [editing, fields])

  return (
    <Card>
      <CardHeader
        title="Scheduled reports"
        description="Email a weekly summary of this report to your team."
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
                  <p className="flex flex-wrap items-center gap-2 text-sm font-medium">
                    {t("Every {day} at {time}", { day: t(humanize(s.report_day)), time: s.send_time ?? "09:00" })}
                    <Badge tone="accent">{s.timezone}</Badge>
                    {!s.is_active && <Badge>Paused</Badge>}
                  </p>
                  <p className="truncate text-xs text-muted">
                    {t("To {recipients}", { recipients: (s.recipients ?? []).join(", ") })}
                    {s.is_active && s.next_run_at ? t(". Next on {date}", { date: formatDate(s.next_run_at, true) }) : ""}
                    {s.last_sent_at ? t(". Last sent {date}", { date: formatDate(s.last_sent_at, true) }) : ""}
                  </p>
                </div>
                <div className="flex items-center gap-1">
                  <Switch
                    label={s.is_active ? t("Pause schedule") : t("Resume schedule")}
                    checked={s.is_active}
                    onCheckedChange={(v) => update.mutate({ id: s.id, body: { is_active: v } })}
                  />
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
      <ResourceFormDialog
        open={creating}
        onClose={() => setCreating(false)}
        title="Schedule a weekly report"
        fields={fields}
        submitLabel="Schedule"
        onSubmit={(v) => create.mutateAsync(toBody(v))}
      />
      <ResourceFormDialog
        open={!!editing}
        onClose={() => setEditing(null)}
        title="Edit scheduled report"
        fields={editFields}
        initial={editing as unknown as Record<string, unknown>}
        onSubmit={(v) => update.mutateAsync({ id: editing!.id, body: toBody(v) })}
      />
    </Card>
  )
}
