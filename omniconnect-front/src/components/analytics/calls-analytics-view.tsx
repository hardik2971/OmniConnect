"use client"

import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { Avatar } from "@/components/ui/avatar"
import { Select } from "@/components/ui/input"
import { Progress } from "@/components/ui/progress"
import { DataTable } from "@/components/shared/data-table"
import { DateRange, rangeToParams, type RangeKey } from "@/components/shared/date-range"
import { PageHeader } from "@/components/shared/page-header"
import { ErrorState } from "@/components/shared/states"
import { AnalyticsNav, ChartsGrid, ExportButton, OverviewGrid, ReportSchedulesCard } from "@/components/analytics/analytics-shared"
import { callAnalyticsApi, callReportSchedulesApi } from "@/api/analytics.api"
import { formatDuration, formatNumber } from "@/lib/utils"

const LABELS: Record<string, string> = {
  total_calls: "Calls",
  answered_calls: "Answered",
  missed_calls: "Missed",
  inbound_calls: "Inbound",
  outbound_calls: "Outbound",
  avg_duration_seconds: "Avg. call length",
  total_duration_seconds: "Total talk time",
  answer_rate: "Answer rate",
}

export function CallsAnalyticsView() {
  const [range, setRange] = useState<RangeKey>("30d")
  const [agent, setAgent] = useState("")
  const params = { ...rangeToParams(range), agent_id: agent || undefined }
  const filters = useQuery({ queryKey: ["analytics", "calls", "filters"], queryFn: callAnalyticsApi.filters })
  const overview = useQuery({ queryKey: ["analytics", "calls", "overview", params], queryFn: () => callAnalyticsApi.overview(params) })
  const charts = useQuery({ queryKey: ["analytics", "calls", "charts", params], queryFn: () => callAnalyticsApi.charts(params) })
  const agents = useQuery({ queryKey: ["analytics", "calls", "agents", params], queryFn: () => callAnalyticsApi.agentPerformance(params) })

  return (
    <>
      <PageHeader
        title="WhatsApp call analytics"
        description="Call volume, answer rates and how each agent handles calls."
        actions={<ExportButton fetcher={() => callAnalyticsApi.export(params)} filename={`call-analytics-${params.from}-${params.to}.csv`} />}
      />
      <AnalyticsNav />
      <div className="mb-6 flex flex-wrap items-center gap-2">
        <DateRange value={range} onChange={setRange} />
        <Select aria-label="Agent" value={agent} onChange={(e) => setAgent(e.target.value)} className="h-9 w-44">
          <option value="">All agents</option>
          {(filters.data?.agents ?? []).map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
        </Select>
      </div>
      {overview.error ? <ErrorState error={overview.error} onRetry={() => overview.refetch()} /> : <OverviewGrid data={overview.data} loading={overview.isLoading} labels={LABELS} />}
      {charts.error ? <ErrorState error={charts.error} onRetry={() => charts.refetch()} /> : <ChartsGrid data={charts.data} loading={charts.isLoading} />}

      <h2 className="mb-3 text-lg font-semibold">Agent performance</h2>
      <DataTable
        className="mb-8"
        rows={agents.data ?? []}
        rowKey={(r) => r.agent_id}
        loading={agents.isLoading}
        error={agents.error}
        onRetry={() => agents.refetch()}
        empty={{ title: "No calls handled in this period" }}
        columns={[
          {
            key: "name",
            header: "Agent",
            cell: (r) => (
              <span className="flex items-center gap-2.5">
                <Avatar name={r.name} size={28} />
                <span className="font-medium">{r.name}</span>
              </span>
            ),
          },
          { key: "calls", header: "Calls", cell: (r) => <span className="tabular-nums">{formatNumber(r.calls)}</span> },
          { key: "answered", header: "Answered", cell: (r) => <span className="tabular-nums">{formatNumber(r.answered)}</span> },
          { key: "missed", header: "Missed", cell: (r) => <span className="tabular-nums text-danger">{formatNumber(r.missed)}</span> },
          {
            key: "rate",
            header: "Answer rate",
            hideOnMobile: true,
            cell: (r) => {
              const pct = r.calls ? ((r.answered ?? 0) / r.calls) * 100 : 0
              return (
                <div className="flex w-32 items-center gap-2">
                  <Progress value={pct} />
                  <span className="text-xs tabular-nums text-muted">{pct.toFixed(0)}%</span>
                </div>
              )
            },
          },
          { key: "avg", header: "Avg. length", cell: (r) => <span className="tabular-nums">{r.avg_duration_seconds !== undefined ? formatDuration(r.avg_duration_seconds) : "—"}</span> },
        ]}
      />
      <ReportSchedulesCard api={callReportSchedulesApi} queryKey={["analytics", "calls", "schedules"]} />
    </>
  )
}
