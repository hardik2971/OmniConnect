"use client"

import { useState } from "react"
import { Select } from "@/components/ui/input"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { ConnectorsNav, StatusCode } from "@/components/connectors/connectors-nav"
import { connectorApiApi, type ApiLog } from "@/api/connectors.api"
import { useList } from "@/hooks/use-list"
import { formatDate } from "@/lib/utils"

export function ApiLogsView() {
  const [status, setStatus] = useState("")
  const list = useList<ApiLog>(["connector-api", "logs"], (p) => connectorApiApi.logs(p), { filters: { status: status || undefined }, perPage: 50 })
  return (
    <>
      <PageHeader title="API logs" description="Every request made with your API tokens, newest first." />
      <ConnectorsNav />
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
        toolbar={
          <Select aria-label="Result" value={status} onChange={(e) => { setStatus(e.target.value); list.setPage(1) }} className="h-9 w-36">
            <option value="">All results</option>
            <option value="success">Successful</option>
            <option value="error">Failed</option>
          </Select>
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
    </>
  )
}
