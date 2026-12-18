"use client"

import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { Activity, CircleCheck, Timer, TriangleAlert } from "lucide-react"
import { Dialog } from "@/components/ui/dialog"
import { Select } from "@/components/ui/input"
import { StatCard } from "@/components/shared/stat-card"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { ConnectorsNav, StatusCode } from "@/components/connectors/connectors-nav"
import { connectorApiApi, type ApiLog } from "@/api/connectors.api"
import { useList } from "@/hooks/use-list"
import { T, useT } from "@/lib/i18n"
import { formatDate } from "@/lib/utils"

const pretty = (v: unknown) => (v == null || v === "" ? "" : typeof v === "string" ? v : JSON.stringify(v, null, 2))

function LogDetails({ log }: { log: ApiLog }) {
  const body = pretty(log.request_body)
  const response = pretty(log.response_summary)
  const t = useT()
  return (
    <div className="space-y-4 text-sm">
      <dl className="grid grid-cols-[110px_1fr] gap-y-2">
        <dt className="text-muted"><T>Status</T></dt>
        <dd>
          <StatusCode code={log.status_code} />
        </dd>
        <dt className="text-muted"><T>Token</T></dt>
        <dd>{log.token_name ?? "—"}</dd>
        <dt className="text-muted"><T>Time taken</T></dt>
        <dd>{log.response_time_ms != null ? `${log.response_time_ms} ms` : "—"}</dd>
        <dt className="text-muted"><T>IP address</T></dt>
        <dd className="font-mono text-xs">{log.ip_address ?? "—"}</dd>
        <dt className="text-muted"><T>Client</T></dt>
        <dd className="break-words">{log.user_agent ?? "—"}</dd>
      </dl>
      {log.error_message && <p className="rounded-lg bg-danger-soft px-3 py-2 text-danger">{log.error_message}</p>}
      {[
        ["Request body", body],
        ["Response", response],
      ].map(([title, text]) => (
        <div key={title}>
          <p className="mb-1.5 text-[13px] font-medium">{t(title)}</p>
          <pre className="scrollbar-thin max-h-60 overflow-auto whitespace-pre-wrap rounded-xl bg-surface-2 p-3 font-mono text-xs">{text || t("Nothing was recorded.")}</pre>
        </div>
      ))}
    </div>
  )
}

export function ApiLogsView() {
  const t = useT()
  const [status, setStatus] = useState("")
  const [tokenId, setTokenId] = useState("")
  const [open, setOpen] = useState<ApiLog | null>(null)
  // Every token, revoked ones too: their requests stay in the log.
  const tokens = useQuery({ queryKey: ["connector-api", "tokens", "all-for-logs"], queryFn: () => connectorApiApi.tokens({ status: "all", per_page: 100 }) })
  const stats = useQuery({
    queryKey: ["connector-api", "log-stats", tokenId],
    queryFn: () => connectorApiApi.logStats({ days: 30, token_id: tokenId || undefined }),
  })
  const s = stats.data
  const list = useList<ApiLog>(["connector-api", "logs"], (p) => connectorApiApi.logs(p), {
    filters: { status: status || undefined, token_id: tokenId || undefined },
    perPage: 50,
  })
  return (
    <>
      <PageHeader title="API logs" description="Every request made with your API tokens, newest first." />
      <ConnectorsNav />
      <div className="mb-5 grid grid-cols-2 gap-3 xl:grid-cols-4">
        <StatCard label="Requests" value={s?.total} loading={stats.isLoading} icon={<Activity />} hint="Last 30 days" />
        <StatCard label="Success rate" value={s?.success_rate ?? 0} format={(n) => (s && s.success_rate === null ? "—" : `${n.toFixed(1)}%`)} loading={stats.isLoading} tone="info" icon={<CircleCheck />} hint="Answered with a 2xx code" />
        <StatCard label="Average time" value={s?.average_ms ?? 0} format={(n) => (s && s.average_ms === null ? "—" : `${Math.round(n)} ms`)} loading={stats.isLoading} tone="accent" icon={<Timer />} />
        <StatCard
          label="Errors"
          value={(s?.by_class["4xx"] ?? 0) + (s?.by_class["5xx"] ?? 0)}
          loading={stats.isLoading}
          tone="danger"
          icon={<TriangleAlert />}
          hint={s ? `${s.by_class["4xx"]} from requests, ${s.by_class["5xx"]} from our server` : undefined}
        />
      </div>
      <DataTable<ApiLog>
        rows={list.items}
        rowKey={(l) => l.id}
        loading={list.isLoading}
        fetching={list.isFetching}
        error={list.error}
        onRetry={() => list.refetch()}
        pagination={list.pagination}
        onPageChange={list.setPage}
        search={list.search}
        onSearch={list.setSearch}
        searchPlaceholder="Search by path"
        onRowClick={setOpen}
        toolbar={
          <div className="flex flex-wrap gap-2">
            <Select aria-label={t("API token")} value={tokenId} onChange={(e) => setTokenId(e.target.value)} className="h-9 w-48">
              <option value="">All tokens</option>
              {(tokens.data?.items ?? []).map((x) => (
                <option key={x.id} value={x.id}>
                  {x.name}
                </option>
              ))}
            </Select>
            <Select aria-label={t("Result")} value={status} onChange={(e) => { setStatus(e.target.value); list.setPage(1) }} className="h-9 w-36">
              <option value="">All results</option>
              <option value="success">Successful</option>
              <option value="error">Failed</option>
            </Select>
          </div>
        }
        empty={{ title: "No API requests yet", description: "Requests appear here as soon as a token is used." }}
        columns={[
          { key: "status", header: "Status", cell: (l) => <StatusCode code={l.status_code} /> },
          {
            key: "request",
            header: "Request",
            cell: (l) => (
              <div className="min-w-0">
                <span className="font-mono text-xs">
                  <span className="mr-2 font-semibold text-primary">{l.method}</span>
                  {l.endpoint}
                </span>
                {l.error_message && <p className="max-w-md truncate text-xs text-danger">{l.error_message}</p>}
              </div>
            ),
          },
          { key: "token", header: "Token", hideOnMobile: true, cell: (l) => l.token_name ?? <span className="text-muted">—</span> },
          { key: "duration", header: "Time", hideOnMobile: true, cell: (l) => <span className="tabular-nums text-muted">{l.response_time_ms != null ? `${l.response_time_ms} ms` : "—"}</span> },
          { key: "ip", header: "IP", hideOnMobile: true, cell: (l) => <span className="font-mono text-xs text-muted">{l.ip_address ?? "—"}</span> },
          { key: "at", header: "When", cell: (l) => <span className="text-muted">{formatDate(l.created_at, true)}</span> },
        ]}
      />
      <Dialog open={!!open} onClose={() => setOpen(null)} title={open ? `${open.method} ${open.endpoint}` : ""} description={open ? formatDate(open.created_at, true) : undefined} size="lg">
        {open && <LogDetails log={open} />}
      </Dialog>
    </>
  )
}
