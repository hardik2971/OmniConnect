"use client"

import { useEffect, useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { PhoneIncoming, PhoneOff, PhoneOutgoing } from "lucide-react"
import { phoneCallsApi, type PhoneCall } from "@/api/phone.api"
import { CallMinutes } from "@/components/calling/call-minutes"
import { CallsNav } from "@/components/calling/calls-nav"
import { PhoneCallDialog } from "@/components/calling/phone-calls-view"
import { confirm } from "@/components/shared/confirm"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { StatusBadge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { useMutate } from "@/hooks/use-mutate"
import { useT } from "@/lib/i18n"
import { cn, formatDuration } from "@/lib/utils"
import { useAuthStore } from "@/store/auth-store"

const POLL_MS = 3000
const CAN_END = ["owner", "administrator", "automation_manager", "broadcast_manager"]

/** Ticks every second so the call lengths count up between two refreshes. */
function useNow(): number {
  const [now, setNow] = useState(() => Date.now())
  useEffect(() => {
    const id = setInterval(() => setNow(Date.now()), 1000)
    return () => clearInterval(id)
  }, [])
  return now
}

export function LiveCallsView() {
  const t = useT()
  const now = useNow()
  const roles = useAuthStore((s) => s.roles)
  const canEnd = roles.some((r) => CAN_END.includes(r))
  const [open, setOpen] = useState<string | null>(null)
  const q = useQuery({ queryKey: ["phone", "live"], queryFn: phoneCallsApi.live, refetchInterval: POLL_MS, refetchIntervalInBackground: false })
  const end = useMutate((id: string) => phoneCallsApi.end(id), { success: "Ending the call", invalidate: [["phone", "live"], ["phone", "calls"]] })
  const calls = q.data ?? []

  return (
    <>
      <PageHeader
        title="Live calls"
        description="Phone calls going on right now on all your numbers. The list refreshes every few seconds."
        actions={
          <span className="flex items-center gap-2 text-sm text-muted" aria-live="polite">
            <span className={cn("size-2 rounded-full", q.isError ? "bg-danger" : "animate-pulse bg-success")} aria-hidden />
            {t("{count} going on", { count: calls.length })}
          </span>
        }
      />
      <CallsNav />
      <CallMinutes className="mb-6" />
      <DataTable<PhoneCall>
        rows={calls}
        rowKey={(c) => c.id}
        loading={q.isLoading}
        error={q.error}
        onRetry={() => q.refetch()}
        onRowClick={(c) => setOpen(c.id)}
        empty={{ title: "No calls right now", description: "Calls your voice bots take or make show up here while they're going on." }}
        columns={[
          {
            key: "who",
            header: "Caller",
            cell: (c) => (
              <span className="flex items-center gap-2.5">
                <span className={cn("flex size-8 shrink-0 items-center justify-center rounded-full", c.direction === "inbound" ? "bg-info-soft text-info" : "bg-accent-soft text-accent")}>
                  {c.direction === "inbound" ? <PhoneIncoming className="size-4" aria-label={t("Incoming")} /> : <PhoneOutgoing className="size-4" aria-label={t("Outgoing")} />}
                </span>
                <span className="min-w-0">
                  <span className="block truncate font-medium">{c.contact?.name ?? c.number}</span>
                  {c.contact && <span className="block truncate text-xs text-muted">{c.number}</span>}
                </span>
              </span>
            ),
          },
          { key: "line", header: "Your number", hideOnMobile: true, cell: (c) => (c.line ? <span title={c.line.number}>{c.line.name}</span> : <span className="text-muted">—</span>) },
          { key: "bot", header: "Voice bot or teammate", hideOnMobile: true, cell: (c) => c.voice_bot?.name ?? c.agent?.name ?? <span className="text-muted">—</span> },
          { key: "status", header: "Status", cell: (c) => <StatusBadge status={c.status} /> },
          {
            key: "length",
            header: "Length",
            cell: (c) => (
              <span className="tabular-nums">
                {c.answered_at ? formatDuration((now - new Date(c.answered_at).getTime()) / 1000) : <span className="text-muted">{t("Ringing")}</span>}
              </span>
            ),
          },
          ...(canEnd
            ? [
                {
                  key: "actions",
                  header: <span className="sr-only">Actions</span>,
                  className: "text-right",
                  cell: (c: PhoneCall) =>
                    // Exotel has no way to hang up a call from here.
                    c.provider === "exotel" ? (
                      <span className="text-xs text-muted">{t("Hang up on the phone")}</span>
                    ) : (
                      <Button
                        variant="outline"
                        size="sm"
                        loading={end.isPending && end.variables === c.id}
                        onClick={async (e) => {
                          e.stopPropagation()
                          if (await confirm({ title: t("End this call?"), description: "The call is hung up for the caller and the bot right away.", danger: true, confirmLabel: "End call" })) end.mutate(c.id)
                        }}
                      >
                        <PhoneOff /> End call
                      </Button>
                    ),
                },
              ]
            : []),
        ]}
      />
      {open && <PhoneCallDialog id={open} onClose={() => setOpen(null)} />}
    </>
  )
}
