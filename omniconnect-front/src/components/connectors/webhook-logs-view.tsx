"use client"

import { useState } from "react"
import { useRouter, useSearchParams } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { RotateCw } from "lucide-react"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Select } from "@/components/ui/input"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { ConnectorsNav, StatusCode, toOptions } from "@/components/connectors/connectors-nav"
import { connectorWebhooksApi, type WebhookLog } from "@/api/connectors.api"
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import { T, useT } from "@/lib/i18n"
import { formatDate } from "@/lib/utils"

const TEST_EVENT = "test"

function pretty(v: unknown) {
  if (v === null || v === undefined) return ""
  try {
    return typeof v === "string" ? v : JSON.stringify(v, null, 2)
  } catch {
    return String(v)
  }
}

export function WebhookLogsView() {
  const router = useRouter()
  const t = useT()
  const webhookId = useSearchParams().get("webhook_id") ?? ""
  const [event, setEvent] = useState("")
  const [open, setOpen] = useState<WebhookLog | null>(null)
  const hooks = useQuery({ queryKey: ["webhooks", "list", "all"], queryFn: () => connectorWebhooksApi.list({ per_page: 100 }) })
  const events = useQuery({ queryKey: ["webhooks", "events"], queryFn: connectorWebhooksApi.events })
  const eventOptions = [...toOptions(events.data), { value: TEST_EVENT, label: t("Test delivery") }]
  const eventLabel = (v: string) => eventOptions.find((o) => o.value === v)?.label ?? v
  const retry = useMutate((id: string) => connectorWebhooksApi.retry(id), {
    success: "Delivery sent again",
    invalidate: [["webhooks"]],
    onSuccess: () => setOpen(null),
  })
  const list = useList<WebhookLog>(["webhooks", "logs"], (p) => connectorWebhooksApi.logs(p), {
    filters: { webhook_id: webhookId || undefined, event_type: event || undefined },
    perPage: 50,
  })

  return (
    <>
      <PageHeader title="Webhook logs" description="Each delivery, the response your server returned and how many retries it took." />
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
        search={list.search}
        onSearch={list.setSearch}
        searchPlaceholder="Search by endpoint URL"
        onRowClick={setOpen}
        toolbar={
          <>
            <Select
              aria-label={t("Webhook")}
              value={webhookId}
              onChange={(e) => {
                list.setPage(1)
                router.replace(e.target.value ? `/connectors/webhooks/logs?webhook_id=${e.target.value}` : "/connectors/webhooks/logs")
              }}
              className="h-9 w-52"
            >
              <option value="">All webhooks</option>
              {(hooks.data?.items ?? []).map((h) => (
                <option key={h.id} value={h.id}>
                  {h.name || h.url}
                </option>
              ))}
            </Select>
            <Select
              aria-label={t("Event")}
              value={event}
              onChange={(e) => {
                setEvent(e.target.value)
                list.setPage(1)
              }}
              className="h-9 w-48"
            >
              <option value="">All events</option>
              {eventOptions.map((o) => (
                <option key={o.value} value={o.value}>
                  {o.label}
                </option>
              ))}
            </Select>
          </>
        }
        empty={{ title: "No deliveries yet", description: "Deliveries are logged as soon as an event fires." }}
        columns={[
          {
            key: "status",
            header: "Status",
            cell: (l) => (l.status_code ? <StatusCode code={l.status_code} /> : <span className="text-xs text-muted">{t(l.response_body ? "Failed" : "Pending")}</span>),
          },
          { key: "event", header: "Event", cell: (l) => <Badge tone={l.event_type === TEST_EVENT ? "neutral" : "accent"}>{eventLabel(l.event_type)}</Badge> },
          { key: "url", header: "Endpoint", hideOnMobile: true, cell: (l) => <span className="block max-w-xs truncate font-mono text-xs text-muted">{l.url}</span> },
          { key: "attempts", header: "Attempts", hideOnMobile: true, cell: (l) => <span className="tabular-nums">{(l.retries_count ?? 0) + 1}</span> },
          { key: "time", header: "Time", hideOnMobile: true, cell: (l) => <span className="tabular-nums text-muted">{l.response_time_ms != null ? `${l.response_time_ms} ms` : "—"}</span> },
          { key: "at", header: "When", cell: (l) => <span className="text-muted">{formatDate(l.last_attempt_at ?? l.created_at, true)}</span> },
        ]}
      />
      <Dialog
        open={!!open}
        onClose={() => setOpen(null)}
        title="Delivery details"
        description={open ? `${eventLabel(open.event_type)}, ${formatDate(open.created_at, true)}` : undefined}
        size="lg"
        footer={
          open && (
            <Button variant="outline" loading={retry.isPending} onClick={() => retry.mutate(open.id)}>
              <RotateCw /> Send again
            </Button>
          )
        }
      >
        {open && (
          <div className="space-y-3 text-sm">
            <div className="flex items-center gap-2">
              <StatusCode code={open.status_code} />
              <span className="truncate font-mono text-xs text-muted">{open.url}</span>
            </div>
            <p className="text-[13px] font-medium"><T>Request body</T></p>
            <pre className="scrollbar-thin max-h-60 overflow-auto rounded-xl bg-surface-2 p-3 font-mono text-xs">{pretty(open.request_payload) || t("No payload was recorded.")}</pre>
            <p className="text-[13px] font-medium"><T>Response body</T></p>
            <pre className="scrollbar-thin max-h-60 overflow-auto rounded-xl bg-surface-2 p-3 font-mono text-xs whitespace-pre-wrap">{open.response_body || t("No response body was recorded.")}</pre>
          </div>
        )}
      </Dialog>
    </>
  )
}
