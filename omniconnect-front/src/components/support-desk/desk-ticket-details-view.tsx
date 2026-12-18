"use client"

import { useState } from "react"
import { useSearchParams } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { CheckCheck, Send } from "lucide-react"
import { supportDeskApi } from "@/api/support.api"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Card } from "@/components/ui/card"
import { Textarea } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { PageHeader } from "@/components/shared/page-header"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { TicketThread } from "@/components/help/ticket-details-view"
import { TICKET_CATEGORY } from "@/components/help/tickets-view"
import { DESK_STATUS } from "@/components/support-desk/desk-tickets-view"
import { useMutate } from "@/hooks/use-mutate"
import { formatDate, humanize } from "@/lib/utils"
import { useT } from "@/lib/i18n"

export function DeskTicketDetailsView() {
  const id = useSearchParams().get("id")
  const q = useQuery({ queryKey: ["support-desk", "one", id], queryFn: () => supportDeskApi.get(id!), enabled: !!id, refetchInterval: 60_000 })
  const [body, setBody] = useState("")
  const tr = useT()
  const reply = useMutate((resolve: boolean) => supportDeskApi.reply(id!, { body: body.trim(), resolve }), {
    success: "Answer sent",
    invalidate: [["support-desk"]],
    onSuccess: () => setBody(""),
  })

  if (!id) return <EmptyState title="No ticket selected" description="Open one from the support desk." />
  if (q.error) return <ErrorState error={q.error} onRetry={() => q.refetch()} />
  const t = q.data
  if (!t) return <Skeleton className="h-96 rounded-[var(--radius-lg)]" />

  const facts: [string, string][] = [
    ["Workspace", [t.workspace.name, t.workspace.code].filter(Boolean).join(", ")],
    ["From", [t.requested_by ?? tr("Former member"), t.requester_email].filter(Boolean).join(", ")],
    ["Topic", tr(TICKET_CATEGORY[t.category])],
    ["Priority", tr(humanize(t.priority))],
  ]
  return (
    <>
      <PageHeader
        back="/support-desk"
        title={t.subject}
        description={tr("Ticket #{number}, sent {date}", { number: t.number, date: formatDate(t.created_at, true) })}
        actions={
          <Badge tone={DESK_STATUS[t.status].tone} dot>
            {tr(DESK_STATUS[t.status].label)}
          </Badge>
        }
      />
      <div className="mx-auto max-w-3xl space-y-4">
        <Card className="p-4">
          <dl className="grid grid-cols-1 gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
            {facts.map(([label, value]) => (
              <div key={label} className="min-w-0">
                <dt className="text-xs text-muted">{tr(label)}</dt>
                <dd className="break-words">{value}</dd>
              </div>
            ))}
          </dl>
        </Card>
        <TicketThread messages={t.messages} getFile={(messageId) => supportDeskApi.attachment(t.id, messageId)} />
        <Card className="p-4">
          <form
            onSubmit={(e) => {
              e.preventDefault()
              if (body.trim()) reply.mutate(false)
            }}
          >
            <Textarea value={body} maxLength={10000} onChange={(e) => setBody(e.target.value)} placeholder="Write an answer. The customer sees your name." aria-label={tr("Answer")} />
            <div className="mt-3 flex flex-wrap justify-end gap-2">
              <Button type="button" variant="outline" disabled={!body.trim() || reply.isPending} onClick={() => reply.mutate(true)}>
                <CheckCheck /> Send and mark as resolved
              </Button>
              <Button type="submit" loading={reply.isPending} disabled={!body.trim()}>
                <Send /> Send answer
              </Button>
            </div>
          </form>
        </Card>
      </div>
    </>
  )
}
