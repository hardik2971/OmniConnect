"use client"

import { useState } from "react"
import Link from "next/link"
import { useSearchParams } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { MessagesSquare } from "lucide-react"
import { whatsappFlowsApi } from "@/api/automations.api"
import { Badge } from "@/components/ui/badge"
import { buttonClass } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { DataTable } from "@/components/shared/data-table"
import { ExportButton } from "@/components/shared/export-button"
import { PageHeader } from "@/components/shared/page-header"
import { ErrorState } from "@/components/shared/states"
import { useList } from "@/hooks/use-list"
import { answerText, flowQuestions } from "@/lib/flow-answers"
import { T, useT } from "@/lib/i18n"
import { formatDate, humanize } from "@/lib/utils"
import type { FlowSubmission } from "@/types/models"

/** What customers filled in for one WhatsApp Flow. */
export function FlowAnswersView() {
  const t = useT()
  const id = useSearchParams().get("id") ?? ""
  const [tests, setTests] = useState(false)
  const [open, setOpen] = useState<FlowSubmission | null>(null)
  const flow = useQuery({ queryKey: ["whatsapp-flows", id], queryFn: () => whatsappFlowsApi.get(id), enabled: !!id })
  const include_test = tests ? "1" : undefined
  const list = useList<FlowSubmission>(["whatsapp-flows", id, "submissions"], (p) => whatsappFlowsApi.submissions(id, p), { enabled: !!id, filters: { include_test } })

  if (!id) return <ErrorState error={new Error("No form selected. Open one from WhatsApp Flows.")} />
  if (flow.error) return <ErrorState error={flow.error} onRetry={() => flow.refetch()} />

  const questions = flowQuestions(flow.data?.json)
  const label = (key: string) => questions[key]?.label ?? humanize(key)
  const summary = (s: FlowSubmission) =>
    Object.entries(s.answers)
      .slice(0, 3)
      .map(([k, v]) => `${label(k)}: ${answerText(v, questions[k])}`)
      .join(" · ")

  return (
    <>
      <PageHeader back="/automations/whatsapp-flows" title={flow.data ? t("Answers: {name}", { name: flow.data.name }) : "Answers"} description="What customers sent with this form." />
      <DataTable<FlowSubmission>
        rows={list.items}
        rowKey={(s) => s.id}
        loading={list.isLoading}
        fetching={list.isFetching}
        error={list.error}
        onRetry={() => list.refetch()}
        pagination={list.pagination}
        onPageChange={list.setPage}
        search={list.search}
        onSearch={list.setSearch}
        searchPlaceholder="Search by name or number"
        onRowClick={setOpen}
        toolbar={
          <>
            <label className="flex min-h-9 cursor-pointer items-center gap-1.5 text-[13px] text-muted">
              <input type="checkbox" className="accent-[var(--primary)]" checked={tests} onChange={(e) => setTests(e.target.checked)} />
              <T>Include tests</T>
            </label>
            <ExportButton filename="form-answers" fetcher={() => whatsappFlowsApi.exportSubmissions(id, { search: list.search || undefined, include_test })} />
          </>
        }
        empty={{ title: list.search ? "No answers match" : "No answers yet", description: "Send the form from a chat, chatbot or template. Answers land here and in the chat." }}
        columns={[
          {
            key: "contact",
            header: "Contact",
            cell: (s) => (
              <span>
                <span className="flex items-center gap-2 font-medium">
                  {s.contact_name ?? t("Unknown")} {s.is_test && <Badge>{t("Test")}</Badge>}
                </span>
                <span className="block text-xs text-muted">{s.contact_phone}</span>
              </span>
            ),
          },
          { key: "answers", header: "Answers", cell: (s) => <p className="line-clamp-2 max-w-xl text-muted">{summary(s) || t("Empty form")}</p> },
          { key: "at", header: "Sent", hideOnMobile: true, cell: (s) => <span className="text-muted">{formatDate(s.submitted_at, true)}</span> },
        ]}
      />
      <Dialog
        open={!!open}
        onClose={() => setOpen(null)}
        title={open?.contact_name ?? "Answers"}
        description={open ? `${open.contact_phone ?? ""} · ${formatDate(open.submitted_at, true)}` : undefined}
        footer={
          open?.conversation_id ? (
            <Link href={`/inbox?c=${open.conversation_id}`} className={buttonClass("outline")}>
              <MessagesSquare /> <T>Open chat</T>
            </Link>
          ) : undefined
        }
      >
        <dl className="space-y-3">
          {Object.entries(open?.answers ?? {}).map(([k, v]) => (
            <div key={k}>
              <dt className="text-[13px] text-muted">{label(k)}</dt>
              <dd className="whitespace-pre-wrap break-words text-sm font-medium">{answerText(v, questions[k])}</dd>
            </div>
          ))}
        </dl>
      </Dialog>
    </>
  )
}
