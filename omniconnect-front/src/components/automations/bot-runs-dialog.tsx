"use client"

import { useState } from "react"
import Link from "next/link"
import { botApi } from "@/api/automations.api"
import { Badge, type Tone } from "@/components/ui/badge"
import { Dialog } from "@/components/ui/dialog"
import { Select } from "@/components/ui/input"
import { DataTable } from "@/components/shared/data-table"
import { useList } from "@/hooks/use-list"
import { formatDate, formatDuration } from "@/lib/utils"
import { useT } from "@/lib/i18n"
import type { BotFlow, BotRun } from "@/types/models"

const STATUS: Record<BotRun["status"], { label: string; tone: Tone }> = {
  running: { label: "Running", tone: "primary" },
  completed: { label: "Finished", tone: "success" },
  handed_off: { label: "Passed to a person", tone: "info" },
  expired: { label: "No reply", tone: "warning" },
  error: { label: "Error", tone: "danger" },
  replaced: { label: "Another chatbot started", tone: "neutral" },
}

/** Every chat the chatbot ran in, and how each run ended. */
export function BotRunsDialog({ flow, onClose }: { flow: BotFlow; onClose: () => void }) {
  const t = useT()
  const [status, setStatus] = useState("")
  const list = useList<BotRun>(["bot-flows", flow.id, "runs"], (p) => botApi.runs(flow.id, p), { perPage: 10, filters: { status: status || undefined } })
  return (
    <Dialog open onClose={onClose} size="xl" title={t("Run history: {name}", { name: flow.name })} description="Each time a customer started this chatbot.">
      <DataTable<BotRun>
        rows={list.items}
        rowKey={(r) => r.id}
        loading={list.isLoading}
        fetching={list.isFetching}
        error={list.error}
        onRetry={() => list.refetch()}
        pagination={list.pagination}
        onPageChange={list.setPage}
        toolbar={
          <Select aria-label={t("Result")} value={status} onChange={(e) => setStatus(e.target.value)} className="h-9 w-52">
            <option value="">Any result</option>
            {Object.entries(STATUS).map(([v, s]) => (
              <option key={v} value={v}>
                {s.label}
              </option>
            ))}
          </Select>
        }
        empty={{ title: status ? "No runs with this result" : "No runs yet", description: "Runs appear here once a customer starts the chatbot." }}
        columns={[
          {
            key: "contact",
            header: "Contact",
            cell: (r) =>
              r.conversation_id ? (
                <Link href={`/inbox?c=${r.conversation_id}`} className="font-medium hover:underline">
                  {r.contact_name ?? t("Unknown")}
                </Link>
              ) : (
                (r.contact_name ?? t("Unknown"))
              ),
          },
          {
            key: "status",
            header: "Result",
            cell: (r) => (
              <Badge tone={STATUS[r.status]?.tone} dot>
                {STATUS[r.status] ? t(STATUS[r.status].label) : r.status}
              </Badge>
            ),
          },
          { key: "steps", header: "Steps", hideOnMobile: true, cell: (r) => <span className="tabular-nums">{r.step_count}</span> },
          { key: "length", header: "Length", hideOnMobile: true, cell: (r) => <span className="tabular-nums">{r.duration_seconds ? formatDuration(r.duration_seconds) : "—"}</span> },
          { key: "started", header: "Started", cell: (r) => <span className="text-muted">{formatDate(r.started_at, true)}</span> },
        ]}
      />
    </Dialog>
  )
}
