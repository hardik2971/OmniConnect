"use client"

import { useState } from "react"
import Link from "next/link"
import { useRouter } from "next/navigation"
import { Copy, Plus } from "lucide-react"
import { voiceCampaignsApi, type VoiceCampaign } from "@/api/phone.api"
import { CallsNav } from "@/components/calling/calls-nav"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { StatusBadge } from "@/components/ui/badge"
import { buttonClass } from "@/components/ui/button"
import { Select } from "@/components/ui/input"
import { useList } from "@/hooks/use-list"
import { T, useT } from "@/lib/i18n"
import { formatDate, formatNumber, humanize } from "@/lib/utils"

const STATUSES = ["scheduled", "running", "paused", "finished", "cancelled"]
/** Everyone whose calls are over. */
export const doneCount = (c: VoiceCampaign) => Math.max(0, c.people_count - c.results.waiting - c.results.calling)

export function VoiceCampaignsView() {
  const t = useT()
  const router = useRouter()
  const [status, setStatus] = useState("")
  const list = useList<VoiceCampaign>(["voice-campaigns", "list"], (p) => voiceCampaignsApi.list(p), { filters: { status: status || undefined }, pollWhile: (rows) => rows.some((r) => r.status === "running") })
  return (
    <>
      <PageHeader
        title="Voice campaigns"
        description="A voice bot calls many contacts, one after the other, and writes down what they say."
        actions={
          <Link href="/calling/voice-campaigns/new" className={buttonClass()}>
            <Plus /> <T>New voice campaign</T>
          </Link>
        }
      />
      <CallsNav />
      <DataTable<VoiceCampaign>
        rows={list.items}
        rowKey={(c) => c.id}
        loading={list.isLoading}
        error={list.error}
        onRetry={() => list.refetch()}
        pagination={list.pagination}
        onPageChange={list.setPage}
        search={list.search}
        onSearch={list.setSearch}
        searchPlaceholder="Search voice campaigns"
        onRowClick={(c) => router.push(`/calling/voice-campaigns/details?id=${c.id}`)}
        toolbar={
          <Select aria-label="Status" value={status} onChange={(e) => setStatus(e.target.value)} className="h-9 w-36">
            <option value="">Any status</option>
            {STATUSES.map((s) => (
              <option key={s} value={s}>
                {humanize(s)}
              </option>
            ))}
          </Select>
        }
        empty={{ title: status ? "No voice campaigns match" : "No voice campaigns yet", description: status ? undefined : "Call people who agreed to it, for example to confirm appointments." }}
        columns={[
          {
            key: "name",
            header: "Campaign",
            cell: (c) => (
              <div className="min-w-0">
                <Link href={`/calling/voice-campaigns/details?id=${c.id}`} onClick={(e) => e.stopPropagation()} className="block truncate font-medium hover:underline">
                  {c.name}
                </Link>
                <p className="truncate text-xs text-muted">{[c.voice_bot_name, c.phone_number].filter(Boolean).join(", ")}</p>
              </div>
            ),
          },
          { key: "status", header: "Status", cell: (c) => <StatusBadge status={c.status} /> },
          { key: "progress", header: "Called", hideOnMobile: true, cell: (c) => <span className="tabular-nums">{c.started_at ? t("{done} of {all}", { done: formatNumber(doneCount(c)), all: formatNumber(c.people_count) }) : "—"}</span> },
          { key: "answered", header: "Answered", hideOnMobile: true, cell: (c) => <span className="tabular-nums">{formatNumber(c.results.answered)}</span> },
          { key: "when", header: "Starts", hideOnMobile: true, cell: (c) => <span className="text-muted">{formatDate(c.started_at ?? c.scheduled_at ?? c.created_at, true)}</span> },
          {
            key: "actions",
            header: <span className="sr-only">{t("Actions")}</span>,
            className: "text-right",
            cell: (c) => (
              <Link
                href={`/calling/voice-campaigns/new?from=${c.id}`}
                onClick={(e) => e.stopPropagation()}
                className={buttonClass("ghost", "icon-sm")}
                aria-label={t("Duplicate {name}", { name: c.name })}
                title={t("Duplicate")}
              >
                <Copy />
              </Link>
            ),
          },
        ]}
      />
    </>
  )
}
