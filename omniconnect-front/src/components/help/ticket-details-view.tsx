"use client"

import { useState } from "react"
import { useSearchParams } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { CheckCheck, Download, Send } from "lucide-react"
import { toast } from "sonner"
import { supportTicketsApi } from "@/api/support.api"
import { Avatar } from "@/components/ui/avatar"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Card } from "@/components/ui/card"
import { Textarea } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { PageHeader } from "@/components/shared/page-header"
import { confirm } from "@/components/shared/confirm"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { AttachmentField, TICKET_CATEGORY, TICKET_STATUS } from "@/components/help/tickets-view"
import { useMutate } from "@/hooks/use-mutate"
import { errorMessage } from "@/lib/http"
import { cn, downloadBlob, formatDate } from "@/lib/utils"
import type { TicketMessage } from "@/types/crm"
import { translate, useT } from "@/lib/i18n"

/** The messages of a ticket, oldest first, for the customer and for the support team. */
export function TicketThread({ messages, getFile }: { messages?: TicketMessage[]; getFile: (messageId: string) => Promise<Blob> }) {
  const download = async (m: TicketMessage) => {
    try {
      downloadBlob(await getFile(m.id), m.attachment!.name)
    } catch (e) {
      toast.error(translate(errorMessage(e)))
    }
  }
  const t = useT()
  return (
    <ul className="space-y-3">
      {messages?.map((m) => {
        const support = m.author_type === "agent"
        return (
          <li key={m.id}>
            <Card className={cn("p-4", support && "border-primary/30 bg-primary-soft/40")}>
              <div className="mb-2 flex items-center gap-2.5">
                <Avatar name={m.author_name} size={28} />
                <span className="text-sm font-medium">{m.author_name ?? t("Former member")}</span>
                {support && <Badge tone="primary">{t("Support")}</Badge>}
                <span className="ml-auto text-xs text-muted">{formatDate(m.created_at, true)}</span>
              </div>
              <p className="whitespace-pre-wrap break-words text-sm leading-relaxed">{m.body}</p>
              {m.attachment && (
                <Button variant="outline" size="sm" className="mt-3 max-w-full" onClick={() => download(m)}>
                  <Download /> <span className="truncate">{m.attachment.name}</span>
                </Button>
              )}
            </Card>
          </li>
        )
      })}
    </ul>
  )
}

export function TicketDetailsView() {
  const id = useSearchParams().get("id")
  const key = ["support-tickets", "one", id]
  const q = useQuery({ queryKey: key, queryFn: () => supportTicketsApi.get(id!), enabled: !!id, refetchInterval: 60_000 })
  const [body, setBody] = useState("")
  const [file, setFile] = useState<File | null>(null)
  const tr = useT()
  const reply = useMutate(() => supportTicketsApi.reply(id!, { body: body.trim(), attachment: file }), {
    success: "Reply sent",
    invalidate: [["support-tickets"]],
    onSuccess: () => {
      setBody("")
      setFile(null)
    },
  })
  const close = useMutate(() => supportTicketsApi.close(id!), { success: "Ticket closed", invalidate: [["support-tickets"]] })

  if (!id) return <EmptyState title="No ticket selected" description="Open one from your list of support tickets." />
  if (q.error) return <ErrorState error={q.error} onRetry={() => q.refetch()} />
  const t = q.data
  if (!t) return <Skeleton className="h-96 rounded-[var(--radius-lg)]" />

  return (
    <>
      <PageHeader
        back="/help/tickets"
        title={t.subject}
        description={tr("Ticket #{number}, {topic}, sent {date}", { number: t.number, topic: tr(TICKET_CATEGORY[t.category]).toLowerCase(), date: formatDate(t.created_at, true) })}
        actions={
          <>
            <Badge tone={TICKET_STATUS[t.status].tone} dot>
              {tr(TICKET_STATUS[t.status].label)}
            </Badge>
            {t.status !== "closed" && (
              <Button
                variant="outline"
                size="sm"
                loading={close.isPending}
                onClick={async () => {
                  if (await confirm({ title: "Close this ticket?", description: "You can't reply to a closed ticket. Open a new one if you need more help.", confirmLabel: "Close ticket" })) close.mutate(undefined)
                }}
              >
                <CheckCheck /> Close ticket
              </Button>
            )}
          </>
        }
      />
      <div className="mx-auto max-w-3xl space-y-4">
        <TicketThread messages={t.messages} getFile={(messageId) => supportTicketsApi.attachment(t.id, messageId)} />
        {t.status === "closed" ? (
          <p className="rounded-xl bg-surface-2 px-4 py-3 text-center text-sm text-muted">{tr("This ticket is closed.")}</p>
        ) : (
          <Card className="p-4">
            <form
              onSubmit={(e) => {
                e.preventDefault()
                if (body.trim()) reply.mutate(undefined)
              }}
            >
              <Textarea value={body} maxLength={10000} onChange={(e) => setBody(e.target.value)} placeholder={t.status === "resolved" ? "Still not fixed? Reply to open this ticket again." : "Write a reply"} aria-label={tr("Reply")} />
              <div className="mt-3 flex flex-wrap items-center justify-between gap-2">
                <AttachmentField file={file} onChange={setFile} />
                <Button type="submit" loading={reply.isPending} disabled={!body.trim()}>
                  <Send /> Send reply
                </Button>
              </div>
            </form>
          </Card>
        )}
      </div>
    </>
  )
}
