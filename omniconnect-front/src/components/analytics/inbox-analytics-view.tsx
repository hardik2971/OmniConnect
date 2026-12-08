"use client"

import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { Avatar } from "@/components/ui/avatar"
import { StatusBadge } from "@/components/ui/badge"
import { Select } from "@/components/ui/input"
import { DataTable } from "@/components/shared/data-table"
import { DateRange, rangeToParams, type RangeKey } from "@/components/shared/date-range"
import { PageHeader } from "@/components/shared/page-header"
import { ErrorState } from "@/components/shared/states"
import { AnalyticsNav, ChartsGrid, ExportButton, OverviewGrid, ReportSchedulesCard } from "@/components/analytics/analytics-shared"
import { inboxAnalyticsApi, inboxReportSchedulesApi } from "@/api/analytics.api"
import { useList } from "@/hooks/use-list"
import { formatDate, formatDuration, formatNumber, humanize } from "@/lib/utils"

const OVERVIEW_LABELS: Record<string, string> = {
  total_conversations: "Conversations",
  new_conversations: "New conversations",
  messages_received: "Messages received",
  messages_sent: "Messages sent",
  avg_first_response_seconds: "Avg. first response",
  avg_resolution_seconds: "Avg. resolution time",
  solved_conversations: "Solved",
  response_rate: "Response rate",
}

type Row = Record<string, unknown>
const str = (v: unknown) => (v === null || v === undefined || v === "" ? "—" : String(v))

export function InboxAnalyticsView() {
  const [range, setRange] = useState<RangeKey>("30d")
  const [operator, setOperator] = useState("")
  const [team, setTeam] = useState("")
  const params = { ...rangeToParams(range), operator_id: operator || undefined, team_id: team || undefined }

  const filters = useQuery({ queryKey: ["analytics", "inbox", "filters"], queryFn: inboxAnalyticsApi.filters })
  const overview = useQuery({ queryKey: ["analytics", "inbox", "overview", params], queryFn: () => inboxAnalyticsApi.overview(params) })
  const charts = useQuery({ queryKey: ["analytics", "inbox", "charts", params], queryFn: () => inboxAnalyticsApi.charts(params) })
  const operators = useQuery({ queryKey: ["analytics", "inbox", "operators", params], queryFn: () => inboxAnalyticsApi.operatorPerformance(params) })
  const messages = useList<Row>(["analytics", "inbox", "messages"], (p) => inboxAnalyticsApi.messages({ ...params, ...p } as never), {
    filters: params,
  })

  return (
    <>
      <PageHeader
        title="Inbox analytics"
        description="How quickly your team answers, and how much they handle."
        actions={<ExportButton fetcher={() => inboxAnalyticsApi.export(params)} filename={`inbox-analytics-${params.from}-${params.to}.csv`} />}
      />
      <AnalyticsNav />
      <div className="mb-6 flex flex-wrap items-center gap-2">
        <DateRange value={range} onChange={setRange} />
        <Select aria-label="Operator" value={operator} onChange={(e) => setOperator(e.target.value)} className="h-9 w-44">
          <option value="">All operators</option>
          {(filters.data?.operators ?? []).map((o) => <option key={o.id} value={o.id}>{o.name}</option>)}
        </Select>
        <Select aria-label="Team" value={team} onChange={(e) => setTeam(e.target.value)} className="h-9 w-40">
          <option value="">All teams</option>
          {(filters.data?.teams ?? []).map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
        </Select>
      </div>

      {overview.error ? <ErrorState error={overview.error} onRetry={() => overview.refetch()} /> : <OverviewGrid data={overview.data} loading={overview.isLoading} labels={OVERVIEW_LABELS} />}
      {charts.error ? <ErrorState error={charts.error} onRetry={() => charts.refetch()} /> : <ChartsGrid data={charts.data} loading={charts.isLoading} />}

      <h2 className="mb-3 text-lg font-semibold">Operator performance</h2>
      <DataTable
        className="mb-8"
        rows={operators.data ?? []}
        rowKey={(r) => r.operator_id}
        loading={operators.isLoading}
        error={operators.error}
        onRetry={() => operators.refetch()}
        empty={{ title: "No operator activity in this period" }}
        columns={[
          {
            key: "name",
            header: "Operator",
            cell: (r) => (
              <span className="flex items-center gap-2.5">
                <Avatar name={r.name} size={28} />
                <span className="font-medium">{r.name}</span>
              </span>
            ),
          },
          { key: "conversations", header: "Conversations", cell: (r) => <span className="tabular-nums">{formatNumber(r.conversations)}</span> },
          { key: "sent", header: "Messages sent", cell: (r) => <span className="tabular-nums">{formatNumber(r.messages_sent)}</span> },
          { key: "solved", header: "Solved", hideOnMobile: true, cell: (r) => <span className="tabular-nums">{formatNumber(r.solved)}</span> },
          { key: "frt", header: "Avg. first response", cell: (r) => <span className="tabular-nums">{r.avg_first_response_seconds !== undefined ? formatDuration(r.avg_first_response_seconds) : "—"}</span> },
          { key: "res", header: "Avg. resolution", hideOnMobile: true, cell: (r) => <span className="tabular-nums">{r.avg_resolution_seconds !== undefined ? formatDuration(r.avg_resolution_seconds) : "—"}</span> },
        ]}
      />

      <h2 className="mb-3 text-lg font-semibold">Messages</h2>
      <DataTable<Row>
        className="mb-8"
        rows={messages.items}
        rowKey={(r) => String(r.id ?? JSON.stringify(r))}
        loading={messages.isLoading}
        fetching={messages.isFetching}
        error={messages.error}
        onRetry={() => messages.refetch()}
        pagination={messages.pagination}
        onPageChange={messages.setPage}
        search={messages.search}
        onSearch={messages.setSearch}
        searchPlaceholder="Search messages"
        empty={{ title: "No messages in this period" }}
        columns={[
          { key: "contact", header: "Contact", cell: (r) => <span className="font-medium">{str(r.contact_name ?? r.contact)}</span> },
          { key: "direction", header: "Direction", cell: (r) => (r.direction === "in" ? "Received" : r.direction === "out" ? "Sent" : str(r.direction)) },
          { key: "type", header: "Type", hideOnMobile: true, cell: (r) => humanize(str(r.type)) },
          { key: "text", header: "Message", hideOnMobile: true, cell: (r) => <span className="block max-w-xs truncate text-muted">{str(r.text)}</span> },
          { key: "operator", header: "Sent by", hideOnMobile: true, cell: (r) => str(r.operator_name ?? r.sender_name) },
          { key: "status", header: "Status", cell: (r) => (r.status ? <StatusBadge status={String(r.status)} /> : "—") },
          { key: "at", header: "When", cell: (r) => <span className="text-muted">{formatDate(r.created_at as string, true)}</span> },
        ]}
      />

      <ReportSchedulesCard api={inboxReportSchedulesApi} queryKey={["analytics", "inbox", "schedules"]} />
    </>
  )
}
