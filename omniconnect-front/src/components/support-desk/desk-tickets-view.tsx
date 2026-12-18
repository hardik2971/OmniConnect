"use client"

import { useState } from "react"
import { useRouter } from "next/navigation"
import { keepPreviousData, useQuery } from "@tanstack/react-query"
import { Headset } from "lucide-react"
import { supportDeskApi } from "@/api/support.api"
import { Badge, type Tone } from "@/components/ui/badge"
import { Tabs } from "@/components/ui/tabs"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { TICKET_CATEGORY } from "@/components/help/tickets-view"
import { useDebounce } from "@/hooks/use-debounce"
import { humanize, timeAgo } from "@/lib/utils"
import type { DeskTicket, TicketStatus } from "@/types/crm"
import { useT } from "@/lib/i18n"

/** The same statuses as the customer's page, from the support team's side. */
export const DESK_STATUS: Record<TicketStatus, { label: string; tone: Tone }> = {
  open: { label: "Needs an answer", tone: "warning" },
  pending: { label: "Waiting for the customer", tone: "primary" },
  resolved: { label: "Resolved", tone: "success" },
  closed: { label: "Closed", tone: "neutral" },
}

type Filter = TicketStatus | "all"

export function DeskTicketsView() {
  const router = useRouter()
  const tr = useT()
  const [status, setStatus] = useState<Filter>("open")
  const [page, setPage] = useState(1)
  const [search, setSearch] = useState("")
  const debounced = useDebounce(search.trim(), 300)
  const q = useQuery({
    queryKey: ["support-desk", { status, page, debounced }],
    queryFn: () => supportDeskApi.list({ status: status === "all" ? undefined : status, page, search: debounced || undefined }),
    placeholderData: keepPreviousData,
    refetchInterval: 60_000,
  })
  const counts = q.data?.counts
  return (
    <>
      <PageHeader title="Support desk" description="Tickets from every workspace. Customers get your answer by email and in the app." />
      <Tabs<Filter>
        className="mb-3"
        size="sm"
        value={status}
        onChange={(v) => {
          setStatus(v)
          setPage(1)
        }}
        items={[...(Object.keys(DESK_STATUS) as TicketStatus[]).map((s) => ({ value: s, label: DESK_STATUS[s].label, count: counts?.[s] })), { value: "all" as const, label: "All", count: counts?.all }]}
      />
      <DataTable<DeskTicket>
        rows={q.data?.items ?? []}
        rowKey={(t) => t.id}
        loading={q.isLoading}
        fetching={q.isFetching}
        error={q.error}
        onRetry={() => q.refetch()}
        pagination={q.data?.pagination}
        onPageChange={setPage}
        search={search}
        onSearch={(s) => {
          setSearch(s)
          setPage(1)
        }}
        searchPlaceholder="Search subject, workspace or email"
        onRowClick={(t) => router.push(`/support-desk/details?id=${t.id}`)}
        empty={{ title: debounced ? "No tickets match your search" : status === "open" ? "Every ticket is answered" : "No tickets here", icon: <Headset /> }}
        columns={[
          {
            key: "subject",
            header: "Ticket",
            cell: (t) => (
              <span className="block min-w-0">
                <span className="block truncate font-medium">{t.subject}</span>
                <span className="block truncate text-xs text-muted">
                  {t.workspace.name} #{t.number}
                </span>
              </span>
            ),
          },
          { key: "from", header: "From", hideOnMobile: true, cell: (t) => <span className="text-muted">{t.requested_by ?? tr("Former member")}</span> },
          { key: "category", header: "Topic", hideOnMobile: true, cell: (t) => <span className="text-muted">{tr(TICKET_CATEGORY[t.category])}</span> },
          { key: "priority", header: "Priority", hideOnMobile: true, cell: (t) => <Badge tone={t.priority === "high" ? "danger" : "neutral"}>{tr(humanize(t.priority))}</Badge> },
          { key: "status", header: "Status", cell: (t) => <Badge tone={DESK_STATUS[t.status].tone}>{tr(DESK_STATUS[t.status].label)}</Badge> },
          { key: "updated", header: "Last message", hideOnMobile: true, cell: (t) => <span className="text-muted">{timeAgo(t.last_reply_at ?? t.created_at)}</span> },
        ]}
      />
    </>
  )
}
