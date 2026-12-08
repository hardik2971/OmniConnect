"use client"

import { useState } from "react"
import { useRouter, useSearchParams } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { Badge } from "@/components/ui/badge"
import { Dialog } from "@/components/ui/dialog"
import { Select } from "@/components/ui/input"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { ConnectorsNav, StatusCode, toOptions } from "@/components/connectors/connectors-nav"
import { connectorWebhooksApi, type WebhookLog } from "@/api/connectors.api"
import { useList } from "@/hooks/use-list"
import { formatDate } from "@/lib/utils"

export function WebhookLogsView() {
  const router = useRouter()
  const webhookId = useSearchParams().get("webhook_id") ?? ""
  const [event, setEvent] = useState("")
  const [open, setOpen] = useState<WebhookLog | null>(null)
  const hooks = useQuery({ queryKey: ["webhooks", "list", "all"], queryFn: () => connectorWebhooksApi.list({ per_page: 100 }) })
  const events = useQuery({ queryKey: ["webhooks", "events"], queryFn: connectorWebhooksApi.events })
  const list = useList<WebhookLog>(["webhooks", "logs"], (p) => connectorWebhooksApi.logs(p), {
    filters: { webhook_id: webhookId || undefined, event: event || undefined },
    perPage: 50,
  })

  return (
    <>
      <PageHeader title="Webhook logs" description="Each delivery attempt, its response and how long it took." />
      <ConnectorsNav />
      <DataTable<WebhookLog>
        rows={list.items}
        rowKey={(l) => l.id}
        loading={list.isLoading}
        fetching={list.isFetching}
        error={list.error}
        onRetry={() => list.refetch()}
        pagination={list.pagination}
        onPageChange={list.setPage}
        onRowClick={setOpen}
        toolbar={
          <>
            <Select
              aria-label="Webhook"
              value={webhookId}
              onChange={(e) => router.replace(e.target.value ? `/connectors/webhooks/logs?webhook_id=${e.target.value}` : "/connectors/webhooks/logs")}
              className="h-9 w-52"
            >
              <option value="">All webhooks</option>
              {(hooks.data?.items ?? []).map((h) => <option key={h.id} value={h.id}>{h.name || h.url}</option>)}
            </Select>
            <Select aria-label="Event" value={event} onChange={(e) => { setEvent(e.target.value); list.setPage(1) }} className="h-9 w-44">
              <option value="">All events</option>
              {toOptions(events.data).map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
            </Select>
          </>
        }
        empty={{ title: "No deliveries yet", description: "Deliveries are logged as soon as an event fires." }}
        columns={[
          { key: "status", header: "Status", cell: (l) => <StatusCode code={l.status_code} /> },
          { key: "event", header: "Event", cell: (l) => <Badge tone="accent">{l.event}</Badge> },
          { key: "url", header: "Endpoint", hideOnMobile: true, cell: (l) => <span className="block max-w-xs truncate font-mono text-xs text-muted">{l.url ?? "—"}</span> },
          { key: "attempts", header: "Attempts", hideOnMobile: true, cell: (l) => <span className="tabular-nums">{l.attempts ?? 1}</span> },
          { key: "duration", header: "Time", hideOnMobile: true, cell: (l) => <span className="tabular-nums text-muted">{l.duration_ms !== undefined ? `${l.duration_ms} ms` : "—"}</span> },
          { key: "at", header: "When", cell: (l) => <span className="text-muted">{formatDate(l.created_at, true)}</span> },
        ]}
      />
      <Dialog open={!!open} onClose={() => setOpen(null)} title="Delivery details" description={open ? `${open.event}, ${formatDate(open.created_at, true)}` : undefined} size="lg">
        {open && (
          <div className="space-y-3 text-sm">
            <div className="flex items-center gap-2">
              <StatusCode code={open.status_code} />
              <span className="font-mono text-xs text-muted">{open.url}</span>
            </div>
            <p className="text-[13px] font-medium">Response body</p>
            <pre className="scrollbar-thin max-h-80 overflow-auto rounded-xl bg-surface-2 p-3 font-mono text-xs">{open.response_body || "No response body was recorded."}</pre>
          </div>
        )}
      </Dialog>
    </>
  )
}
