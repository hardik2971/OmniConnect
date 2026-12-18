"use client"

import { useState } from "react"
import { keepPreviousData, useQuery } from "@tanstack/react-query"
import { Avatar } from "@/components/ui/avatar"
import { Select } from "@/components/ui/input"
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
  toSlices,
  type AnalyticsRange,
  type Kpi,
} from "@/components/analytics/analytics-shared"
import { inboxAnalyticsApi, inboxReportSchedulesApi, type AnalyticsParams, type InboxExportType } from "@/api/analytics.api"
import { useDebounce } from "@/hooks/use-debounce"
import { useT } from "@/lib/i18n"
import { formatDuration, formatNumber } from "@/lib/utils"

const TICKET_KPIS: Kpi[] = [
  { key: "opened_tickets", label: "Chats opened" },
  { key: "open_tickets", label: "Open now" },
  { key: "pending_tickets", label: "Pending now" },
  { key: "solved_tickets", label: "Solved" },
  { key: "solved_by_operator", label: "Solved by your team" },
  { key: "solved_by_bot", label: "Solved by the bot" },
  { key: "missed_chats", label: "Missed chats", hint: "Expired before anyone replied" },
  { key: "expired_tickets", label: "Expired" },
  { key: "average_first_response_time_seconds", label: "Avg. first response", format: "duration" },
  { key: "average_resolution_time_seconds", label: "Avg. resolution time", format: "duration" },
]

const EXPORTS: { value: InboxExportType; label: string }[] = [
  { value: "ticket_level", label: "Every conversation" },
  { value: "operator_performance", label: "Operator performance" },
  { value: "overview", label: "Summary" },
]

const SORTABLE = new Set(["operator_name", "current_open_tickets", "tickets_assigned", "tickets_solved", "missed_chats", "average_first_response_time_seconds", "average_resolution_time_seconds"])

const num = (n?: number) => <span className="tabular-nums">{formatNumber(n ?? 0)}</span>
const dur = (n?: number) => <span className="tabular-nums">{n ? formatDuration(n) : "—"}</span>

export function InboxAnalyticsView() {
  const t = useT()
  const [range, setRange] = useState<AnalyticsRange>("30d")
  const [operator, setOperator] = useState("")
  const [team, setTeam] = useState("")
  const params: AnalyticsParams = { ...rangeParams(range), operator_ids: operator || undefined, team_id: team || undefined }

  const [page, setPage] = useState(1)
  const [search, setSearchRaw] = useState("")
  const debounced = useDebounce(search, 300)
  const [sort, setSort] = useState<{ sort?: string; order?: "asc" | "desc" }>({ sort: "tickets_solved", order: "desc" })
  const tableParams = { ...params, page, limit: 10, search: debounced || undefined, sort_by: sort.sort, sort_order: sort.order }

  const filters = useQuery({ queryKey: ["analytics", "inbox", "filters"], queryFn: inboxAnalyticsApi.filters })
  const overview = useQuery({ queryKey: ["analytics", "inbox", "overview", params], queryFn: () => inboxAnalyticsApi.overview(params) })
  const charts = useQuery({ queryKey: ["analytics", "inbox", "charts", params], queryFn: () => inboxAnalyticsApi.charts(params) })
  const messages = useQuery({ queryKey: ["analytics", "inbox", "messages", params], queryFn: () => inboxAnalyticsApi.messages(params) })
  const operators = useQuery({
    queryKey: ["analytics", "inbox", "operators", tableParams],
    queryFn: () => inboxAnalyticsApi.operatorPerformance(tableParams),
    placeholderData: keepPreviousData,
  })
  const resetPage = <T,>(fn: (v: T) => void) => (v: T) => {
    fn(v)
    setPage(1)
  }

  const c = charts.data
  const m = messages.data

  return (
    <>
      <PageHeader
        title="Inbox analytics"
        description="How quickly your team answers, and how much they handle."
        actions={
          <ExportMenu<InboxExportType>
            options={EXPORTS}
            fetcher={(t) => inboxAnalyticsApi.export({ ...params, export_type: t })}
            filename={(t) => `inbox-${t.replace("_", "-")}-${params.from_date}-to-${params.to_date}.csv`}
          />
        }
      />
      <AnalyticsNav />
      <div className="mb-6 flex flex-wrap items-center gap-2">
        <RangeSelect value={range} onChange={resetPage(setRange)} />
        <Select aria-label={t("Operator")} value={operator} onChange={(e) => resetPage(setOperator)(e.target.value)} className="h-9 w-44">
          <option value="">All operators</option>
          {(filters.data?.operators ?? []).map((o) => (
            <option key={o.id} value={o.id}>
              {o.name}
            </option>
          ))}
        </Select>
        <Select aria-label={t("Team")} value={team} onChange={(e) => resetPage(setTeam)(e.target.value)} className="h-9 w-40">
          <option value="">All teams</option>
          {(filters.data?.teams ?? []).map((t) => (
            <option key={t.id} value={t.id}>
              {t.name}
            </option>
          ))}
        </Select>
      </div>

      {overview.error ? <ErrorState error={overview.error} onRetry={() => overview.refetch()} /> : <KpiGrid data={overview.data} loading={overview.isLoading} kpis={TICKET_KPIS} />}

      {charts.error ? (
        <ErrorState error={charts.error} onRetry={() => charts.refetch()} />
      ) : (
        <div className="mb-6 grid grid-cols-1 gap-6 xl:grid-cols-2">
          <ChartCard
            title="Conversations by day"
            loading={charts.isLoading}
            data={nonEmpty(c?.ticket_status_trend)}
            series={[
              { key: "opened", label: t("Opened") },
              { key: "solved", label: t("Solved") },
              { key: "pending", label: t("Pending") },
              { key: "missed", label: t("Missed") },
            ]}
          />
          <ChartCard
            title="Status in this period"
            kind="pie"
            xKey="name"
            loading={charts.isLoading}
            data={toSlices(c?.status_totals, { solved_by_operator: "Solved by team", solved_by_bot: "Solved by bot" })}
            series={[{ key: "value", label: t("Conversations") }]}
          />
          <ChartCard
            title="Avg. first response (seconds)"
            loading={charts.isLoading}
            data={nonEmpty(c?.frt_trend)}
            series={[{ key: "average_first_response_time_seconds", label: t("First response (s)") }]}
          />
          <ChartCard
            title="Avg. resolution time (minutes)"
            loading={charts.isLoading}
            data={nonEmpty(c?.ticket_duration_trend)}
            series={[
              { key: "duration_minutes", label: t("Resolution (min)") },
              { key: "ticket_count", label: t("Solved") },
            ]}
          />
          <ChartCard
            title="Top tags"
            kind="bar"
            xKey="tag"
            className="xl:col-span-2"
            loading={charts.isLoading}
            data={Array.isArray(c?.tag_counts) ? c.tag_counts : []}
            series={[{ key: "count", label: t("Conversations") }]}
          />
        </div>
      )}

      <h2 className="mb-3 text-lg font-semibold">{t("Messages")}</h2>
      {messages.error ? (
        <ErrorState error={messages.error} onRetry={() => messages.refetch()} />
      ) : (
        <div className="mb-8 grid grid-cols-1 gap-6 xl:grid-cols-2">
          <ChartCard
            title="Sent and received"
            loading={messages.isLoading}
            data={nonEmpty(m?.sent_received_trend)}
            series={[
              { key: "received", label: t("Received") },
              { key: "sent", label: t("Sent") },
            ]}
          />
          <ChartCard
            title="Sent: replies vs. campaigns"
            kind="bar"
            loading={messages.isLoading}
            data={nonEmpty(m?.sent_by_type_trend)}
            series={[
              { key: "session", label: t("Replies") },
              { key: "campaign", label: t("Templates & campaigns") },
            ]}
          />
          <ChartCard
            title="Delivery status"
            kind="pie"
            xKey="name"
            loading={messages.isLoading}
            data={toSlices(m?.delivery_status, { unread: "Received, unread" })}
            series={[{ key: "value", label: t("Messages") }]}
          />
          <ChartCard
            title="Sent by conversation category"
            kind="pie"
            xKey="name"
            loading={messages.isLoading}
            data={toSlices(m?.total_by_type, { service: "Service (replies)", authentication_international: "Authentication (intl.)" })}
            series={[{ key: "value", label: t("Messages") }]}
          />
        </div>
      )}

      <h2 className="mb-3 text-lg font-semibold">{t("Operator performance")}</h2>
      <DataTable
        className="mb-8"
        rows={operators.data?.items ?? []}
        rowKey={(r) => r.operator_id}
        loading={operators.isLoading}
        fetching={operators.isFetching}
        error={operators.error}
        onRetry={() => operators.refetch()}
        pagination={operators.data?.pagination}
        onPageChange={setPage}
        search={search}
        onSearch={(s) => {
          setSearchRaw(s)
          setPage(1)
        }}
        searchPlaceholder="Search operators"
        sort={sort}
        onSortChange={(s) => {
          if (s.sort && SORTABLE.has(s.sort)) {
            setSort(s)
            setPage(1)
          }
        }}
        empty={{ title: "No operator activity in this period" }}
        columns={[
          {
            key: "operator_name",
            header: "Operator",
            sortable: true,
            cell: (r) => (
              <span className="flex items-center gap-2.5">
                <Avatar name={r.operator_name || r.operator_email} size={28} />
                <span className="min-w-0">
                  <span className="block font-medium">{r.operator_name || r.operator_email}</span>
                  {r.operator_name && <span className="block truncate text-xs text-muted">{r.operator_email}</span>}
                </span>
              </span>
            ),
          },
          { key: "current_open_tickets", header: "Open now", sortable: true, cell: (r) => num(r.current_open_tickets) },
          { key: "tickets_assigned", header: "Assigned", sortable: true, hideOnMobile: true, cell: (r) => num(r.tickets_assigned) },
          { key: "tickets_solved", header: "Solved", sortable: true, cell: (r) => num(r.tickets_solved) },
          { key: "missed_chats", header: "Missed", sortable: true, hideOnMobile: true, cell: (r) => num(r.missed_chats) },
          { key: "average_first_response_time_seconds", header: "Avg. first response", sortable: true, cell: (r) => dur(r.average_first_response_time_seconds) },
          { key: "average_resolution_time_seconds", header: "Avg. resolution", sortable: true, hideOnMobile: true, cell: (r) => dur(r.average_resolution_time_seconds) },
        ]}
      />

      <ReportSchedulesCard api={inboxReportSchedulesApi} queryKey={["analytics", "inbox", "schedules"]} />
    </>
  )
}
