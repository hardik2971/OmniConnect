"use client"

import { useState } from "react"
import { keepPreviousData, useQuery } from "@tanstack/react-query"
import { Avatar } from "@/components/ui/avatar"
import { Select } from "@/components/ui/input"
import { Progress } from "@/components/ui/progress"
import { ChartCard } from "@/components/shared/charts"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { ErrorState } from "@/components/shared/states"
import {
  AnalyticsNav,
  ExportMenu,
  KpiGrid,
  RangeSelect,
  ReportSchedulesCard,
  nonEmpty,
  rangeParams,
  type AnalyticsRange,
  type Kpi,
} from "@/components/analytics/analytics-shared"
import { callAnalyticsApi, callReportSchedulesApi, type AnalyticsParams, type CallsExportType } from "@/api/analytics.api"
import { useDebounce } from "@/hooks/use-debounce"
import { formatDate, formatDuration, formatNumber } from "@/lib/utils"
import { useT } from "@/lib/i18n"

const KPIS: Kpi[] = [
  { key: "total_call_volume", label: "Calls" },
  { key: "total_inbound_calls", label: "Incoming" },
  { key: "inbound_answered_calls", label: "Incoming answered" },
  { key: "missed_calls", label: "Missed" },
  { key: "outbound_attempted_calls", label: "Outgoing attempted" },
  { key: "outbound_connected_calls", label: "Outgoing connected" },
  { key: "outbound_connection_rate", label: "Outgoing connection rate", format: "percent" },
  { key: "inbound_missed_rate", label: "Incoming missed rate", format: "percent" },
  { key: "average_call_duration_seconds", label: "Avg. call length", format: "duration" },
  { key: "total_call_duration_seconds", label: "Total talk time", format: "duration" },
]

const EXPORTS: { value: CallsExportType; label: string }[] = [
  { value: "call_level", label: "Every call" },
  { value: "agent_performance", label: "Agent performance" },
  { value: "overview", label: "Summary" },
]

const SORTABLE = new Set(["agent_name", "total_calls_handled", "inbound_answered_calls", "missed_calls", "outbound_connection_rate", "average_call_duration_seconds", "last_call_at"])

const num = (n?: number) => <span className="tabular-nums">{formatNumber(n ?? 0)}</span>

export function CallsAnalyticsView() {
  const t = useT()
  const [range, setRange] = useState<AnalyticsRange>("30d")
  const [agent, setAgent] = useState("")
  const params: AnalyticsParams = { ...rangeParams(range), agent_ids: agent || undefined }

  const [page, setPage] = useState(1)
  const [search, setSearchRaw] = useState("")
  const debounced = useDebounce(search, 300)
  const [sort, setSort] = useState<{ sort?: string; order?: "asc" | "desc" }>({ sort: "total_calls_handled", order: "desc" })
  const tableParams = { ...params, page, limit: 10, search: debounced || undefined, sort_by: sort.sort, sort_order: sort.order }

  const filters = useQuery({ queryKey: ["analytics", "calls", "filters"], queryFn: callAnalyticsApi.filters })
  const overview = useQuery({ queryKey: ["analytics", "calls", "overview", params], queryFn: () => callAnalyticsApi.overview(params) })
  const charts = useQuery({ queryKey: ["analytics", "calls", "charts", params], queryFn: () => callAnalyticsApi.charts(params) })
  const agents = useQuery({
    queryKey: ["analytics", "calls", "agents", tableParams],
    queryFn: () => callAnalyticsApi.agentPerformance(tableParams),
    placeholderData: keepPreviousData,
  })
  const c = charts.data

  return (
    <>
      <PageHeader
        title="WhatsApp call analytics"
        description="Call volume, answer rates and how each agent handles calls."
        actions={
          <ExportMenu<CallsExportType>
            options={EXPORTS}
            fetcher={(t) => callAnalyticsApi.export({ ...params, export_type: t })}
            filename={(t) => `whatsapp-calls-${t.replace("_", "-")}-${params.from_date}-to-${params.to_date}.csv`}
          />
        }
      />
      <AnalyticsNav />
      <div className="mb-6 flex flex-wrap items-center gap-2">
        <RangeSelect
          value={range}
          onChange={(v) => {
            setRange(v)
            setPage(1)
          }}
        />
        <Select
          aria-label={t("Agent")}
          value={agent}
          onChange={(e) => {
            setAgent(e.target.value)
            setPage(1)
          }}
          className="h-9 w-44"
        >
          <option value="">All agents</option>
          {(filters.data?.agents ?? []).map((a) => (
            <option key={a.id} value={a.id}>
              {a.name}
            </option>
          ))}
        </Select>
      </div>

      {overview.error ? <ErrorState error={overview.error} onRetry={() => overview.refetch()} /> : <KpiGrid data={overview.data} loading={overview.isLoading} kpis={KPIS} />}

      {charts.error ? (
        <ErrorState error={charts.error} onRetry={() => charts.refetch()} />
      ) : (
        <div className="mb-6 grid grid-cols-1 gap-6 xl:grid-cols-2">
          <ChartCard
            title="Calls by day"
            className="xl:col-span-2"
            loading={charts.isLoading}
            data={nonEmpty(c?.call_volume_trend)}
            series={[
              { key: "total_calls", label: t("All calls") },
              { key: "inbound_answered", label: t("Incoming answered") },
              { key: "outbound_connected", label: t("Outgoing connected") },
              { key: "missed_calls", label: t("Missed") },
            ]}
          />
          <ChartCard
            title="Call length (seconds)"
            loading={charts.isLoading}
            data={nonEmpty(c?.duration_trend)}
            series={[{ key: "average_call_duration_seconds", label: t("Average") }]}
          />
          <ChartCard
            title="Connection and missed rates (%)"
            loading={charts.isLoading}
            data={nonEmpty(c?.connection_rate_trend)}
            series={[
              { key: "outbound_connection_rate", label: t("Outgoing connected %") },
              { key: "inbound_missed_rate", label: t("Incoming missed %") },
            ]}
          />
        </div>
      )}

      <h2 className="mb-3 text-lg font-semibold">{t("Agent performance")}</h2>
      <DataTable
        className="mb-8"
        rows={agents.data?.items ?? []}
        rowKey={(r) => r.agent_id}
        loading={agents.isLoading}
        fetching={agents.isFetching}
        error={agents.error}
        onRetry={() => agents.refetch()}
        pagination={agents.data?.pagination}
        onPageChange={setPage}
        search={search}
        onSearch={(s) => {
          setSearchRaw(s)
          setPage(1)
        }}
        searchPlaceholder="Search agents"
        sort={sort}
        onSortChange={(s) => {
          if (s.sort && SORTABLE.has(s.sort)) {
            setSort(s)
            setPage(1)
          }
        }}
        empty={{ title: "No calls handled in this period" }}
        columns={[
          {
            key: "agent_name",
            header: "Agent",
            sortable: true,
            cell: (r) => (
              <span className="flex items-center gap-2.5">
                <Avatar name={r.agent_name || r.agent_email} size={28} />
                <span className="font-medium">{r.agent_name || r.agent_email}</span>
              </span>
            ),
          },
          { key: "total_calls_handled", header: "Calls", sortable: true, cell: (r) => num(r.total_calls_handled) },
          { key: "inbound_answered_calls", header: "Answered", sortable: true, cell: (r) => num(r.inbound_answered_calls) },
          { key: "missed_calls", header: "Missed", sortable: true, cell: (r) => <span className="tabular-nums text-danger">{formatNumber(r.missed_calls ?? 0)}</span> },
          {
            key: "outbound_connection_rate",
            header: "Outgoing connected",
            sortable: true,
            hideOnMobile: true,
            cell: (r) => {
              const pct = Math.min(100, Math.max(0, Number(r.outbound_connection_rate ?? 0)))
              return (
                <div className="flex w-32 items-center gap-2">
                  <Progress value={pct} />
                  <span className="text-xs tabular-nums text-muted">{pct.toFixed(0)}%</span>
                </div>
              )
            },
          },
          {
            key: "average_call_duration_seconds",
            header: "Avg. length",
            sortable: true,
            cell: (r) => <span className="tabular-nums">{r.average_call_duration_seconds ? formatDuration(r.average_call_duration_seconds) : "—"}</span>,
          },
          { key: "last_call_at", header: "Last call", sortable: true, hideOnMobile: true, cell: (r) => <span className="text-muted">{r.last_call_at ? formatDate(r.last_call_at, true) : "—"}</span> },
        ]}
      />
      <ReportSchedulesCard api={callReportSchedulesApi} queryKey={["analytics", "calls", "schedules"]} />
    </>
  )
}
