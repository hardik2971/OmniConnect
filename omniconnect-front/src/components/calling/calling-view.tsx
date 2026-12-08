"use client"

import { useEffect, useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { motion } from "framer-motion"
import { CheckCircle2, CircleAlert, PhoneCall, PhoneIncoming, PhoneOff, PhoneOutgoing, ShieldCheck } from "lucide-react"
import { toast } from "sonner"
import { Badge, StatusBadge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Select } from "@/components/ui/input"
import { SkeletonRows } from "@/components/ui/skeleton"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { ResourceFormDialog } from "@/components/shared/resource-form"
import { SettingsFormCard } from "@/components/shared/settings-form"
import { ErrorState } from "@/components/shared/states"
import { callingApi } from "@/api/calling.api"
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import { cn, formatDate, formatDuration, humanize } from "@/lib/utils"
import { onRealtime } from "@/providers/realtime"
import { useCallManager } from "@/components/calling/call-provider"
import type { Call } from "@/types/models"

const LIVE = ["initiated", "ringing", "answered"]

function ReadinessCard() {
  const q = useQuery({ queryKey: ["calls", "readiness"], queryFn: callingApi.readiness })
  const perms = useQuery({ queryKey: ["calls", "permissions"], queryFn: callingApi.permissions })
  return (
    <Card>
      <CardHeader
        title="Calling readiness"
        description="What WhatsApp needs before customers can call you and you can call them."
        action={q.data ? <StatusBadge status={q.data.ready ? "ready" : "pending"} /> : undefined}
      />
      <CardBody className="space-y-5">
        {q.isLoading ? (
          <SkeletonRows rows={3} />
        ) : q.error ? (
          <ErrorState error={q.error} onRetry={() => q.refetch()} />
        ) : (
          <ul className="space-y-2.5">
            {(q.data?.checks ?? []).map((c) => (
              <li key={c.key} className="flex items-start gap-2.5 text-sm">
                {c.ok ? <CheckCircle2 className="mt-0.5 size-4 shrink-0 text-success" /> : <CircleAlert className="mt-0.5 size-4 shrink-0 text-warning" />}
                <span>
                  <span className={cn("font-medium", !c.ok && "text-fg")}>{c.label}</span>
                  {!c.ok && c.hint && <span className="block text-xs text-muted">{c.hint}</span>}
                </span>
              </li>
            ))}
            {(q.data?.checks ?? []).length === 0 && <li className="text-sm text-muted">{q.data?.ready ? "Everything is set up." : "No checks reported yet."}</li>}
          </ul>
        )}
        {perms.data && Object.keys(perms.data).length > 0 && (
          <div>
            <p className="mb-2 flex items-center gap-1.5 text-[13px] font-medium text-muted">
              <ShieldCheck className="size-3.5" /> Your permissions
            </p>
            <div className="flex flex-wrap gap-1.5">
              {Object.entries(perms.data).map(([k, v]) => (
                <Badge key={k} tone={v ? "success" : "neutral"}>
                  {humanize(k)}
                </Badge>
              ))}
            </div>
          </div>
        )}
      </CardBody>
    </Card>
  )
}

function LiveCallBanner({ call, onAnswer, onEnd, busy, canAnswer }: { call: Call; onAnswer: () => void; onEnd: () => void; busy: boolean; canAnswer: boolean }) {
  const ringing = call.status === "ringing" && call.direction === "inbound"
  return (
    <motion.div
      layout
      initial={{ opacity: 0, y: -8 }}
      animate={{ opacity: 1, y: 0 }}
      className="flex flex-col gap-3 rounded-[var(--radius-lg)] border border-primary/30 bg-primary-soft/60 p-4 sm:flex-row sm:items-center"
    >
      <span className="relative flex size-11 items-center justify-center rounded-full bg-primary text-primary-fg">
        {ringing && <span className="absolute inset-0 animate-pulse-ring rounded-full bg-primary" />}
        <PhoneCall className="relative size-5" />
      </span>
      <div className="flex-1">
        <p className="font-medium">{call.contact?.name ?? call.contact?.phone ?? "Unknown caller"}</p>
        <p className="text-xs text-muted">
          {ringing ? "Incoming call" : humanize(call.status)}
          {call.agent ? `, with ${call.agent.name}` : ""}
        </p>
      </div>
      <div className="flex gap-2">
        {ringing && canAnswer && (
          <Button size="sm" onClick={onAnswer} loading={busy}>
            <PhoneIncoming /> Answer
          </Button>
        )}
        <Button size="sm" variant="danger" onClick={onEnd} disabled={busy}>
          <PhoneOff /> {ringing ? "Decline" : "End call"}
        </Button>
      </div>
    </motion.div>
  )
}

export function CallingView() {
  const [direction, setDirection] = useState("")
  const [status, setStatus] = useState("")
  const [dialing, setDialing] = useState(false)
  const list = useList<Call>(["calls", "list"], (p) => callingApi.calls(p), { filters: { direction: direction || undefined, status: status || undefined } })
  const live = useQuery({ queryKey: ["calls", "live"], queryFn: () => callingApi.calls({ status: LIVE.join(","), per_page: 5 }), refetchInterval: 15_000 })
  const manager = useCallManager()
  const { refetch: refetchList } = list
  const { refetch: refetchLive } = live

  useEffect(
    () =>
      onRealtime("call.updated", () => {
        void refetchList()
        void refetchLive()
      }),
    [refetchList, refetchLive],
  )

  const inv = { invalidate: [["calls"]] }
  const endRow = useMutate((id: string) => callingApi.end(id), { success: "Call ended", ...inv })
  // Calls with audio in this tab go through the call manager; other live rows (another agent's, stale) via the API.
  const isMine = (c: Call) => manager.active?.id === c.id
  const end = { isPending: endRow.isPending, mutate: (c: Call) => (isMine(c) ? void manager.hangUp() : endRow.mutate(c.id)) }
  const liveCalls = (live.data?.items ?? []).filter((c) => LIVE.includes(c.status))

  return (
    <>
      <PageHeader
        title="Calls"
        description="WhatsApp voice calls with your customers, answered from the browser."
        actions={
          <Button onClick={() => setDialing(true)} disabled={!!manager.active}>
            <PhoneOutgoing /> Start a call
          </Button>
        }
      />
      {liveCalls.length > 0 && (
        <div className="mb-6 space-y-3">
          {liveCalls.map((c) => (
            <LiveCallBanner
              key={c.id}
              call={c}
              canAnswer={manager.canAnswer && !isMine(c)}
              busy={manager.busy || end.isPending}
              onAnswer={() => void manager.answerCall(c)}
              onEnd={() => end.mutate(c)}
            />
          ))}
        </div>
      )}
      <div className="grid gap-6 xl:grid-cols-[minmax(0,1fr)_360px]">
        <div className="min-w-0">
          <DataTable<Call>
            rows={list.items}
            rowKey={(c) => c.id}
            loading={list.isLoading}
            fetching={list.isFetching}
            error={list.error}
            onRetry={() => list.refetch()}
            pagination={list.pagination}
            onPageChange={list.setPage}
            search={list.search}
            onSearch={list.setSearch}
            searchPlaceholder="Search by contact"
            toolbar={
              <>
                <Select aria-label="Direction" value={direction} onChange={(e) => { setDirection(e.target.value); list.setPage(1) }} className="h-9 w-36">
                  <option value="">All calls</option>
                  <option value="inbound">Incoming</option>
                  <option value="outbound">Outgoing</option>
                </Select>
                <Select aria-label="Status" value={status} onChange={(e) => { setStatus(e.target.value); list.setPage(1) }} className="h-9 w-36">
                  <option value="">Any status</option>
                  {["answered", "ended", "missed", "rejected", "failed", "ringing"].map((s) => <option key={s} value={s}>{humanize(s)}</option>)}
                </Select>
              </>
            }
            empty={{ title: "No calls yet", description: "Calls with customers will be listed here." }}
            columns={[
              {
                key: "contact",
                header: "Contact",
                cell: (c) => (
                  <span className="flex items-center gap-2.5">
                    <span className={cn("flex size-8 items-center justify-center rounded-full", c.direction === "inbound" ? "bg-info-soft text-info" : "bg-accent-soft text-accent")}>
                      {c.direction === "inbound" ? <PhoneIncoming className="size-4" /> : <PhoneOutgoing className="size-4" />}
                    </span>
                    <span>
                      <span className="block font-medium">{c.contact?.name ?? "Unknown"}</span>
                      {c.contact?.phone && <span className="block text-xs text-muted">{c.contact.phone}</span>}
                    </span>
                  </span>
                ),
              },
              { key: "status", header: "Status", cell: (c) => <StatusBadge status={c.status} /> },
              { key: "agent", header: "Agent", hideOnMobile: true, cell: (c) => c.agent?.name ?? <span className="text-muted">—</span> },
              { key: "duration", header: "Length", cell: (c) => <span className="tabular-nums">{c.duration_seconds ? formatDuration(c.duration_seconds) : "—"}</span> },
              { key: "at", header: "When", hideOnMobile: true, cell: (c) => <span className="text-muted">{formatDate(c.started_at ?? c.created_at, true)}</span> },
              {
                key: "actions",
                header: <span className="sr-only">Actions</span>,
                className: "text-right",
                cell: (c) =>
                  LIVE.includes(c.status) ? (
                    <Button size="sm" variant="ghost" className="text-danger" onClick={() => end.mutate(c)}>
                      <PhoneOff /> End
                    </Button>
                  ) : null,
              },
            ]}
          />
        </div>
        <div className="space-y-6">
          <ReadinessCard />
          <SettingsFormCard
            title="Calling settings"
            queryKey={["calls", "settings"]}
            load={async () => {
              // Field names match PATCH /calling/settings; Meta-side values come from settings.meta.
              const s = await callingApi.settings()
              const meta = (s.meta ?? {}) as Record<string, unknown>
              return {
                calling_enabled: !!s.calling_enabled,
                call_icon_visibility: (meta.call_icon_visibility as string) || "DEFAULT",
                callback_permission_status: (meta.callback_permission_status as string) || "DISABLED",
              }
            }}
            save={(v) =>
              callingApi.updateSettings({
                calling_enabled: !!v.calling_enabled,
                call_icon_visibility: v.call_icon_visibility || "DEFAULT",
                callback_permission_status: v.callback_permission_status || "DISABLED",
              })
            }
            fields={[
              { name: "calling_enabled", label: "Accept WhatsApp calls", type: "switch", full: true },
              {
                name: "call_icon_visibility",
                label: "Call button in chats",
                type: "select",
                full: true,
                options: [
                  { value: "DEFAULT", label: "Show" },
                  { value: "DISABLE_ALL", label: "Hide" },
                ],
              },
              {
                name: "callback_permission_status",
                label: "Ask customers for call-back permission",
                type: "select",
                full: true,
                options: [
                  { value: "ENABLED", label: "Yes" },
                  { value: "DISABLED", label: "No" },
                ],
              },
            ]}
          />
        </div>
      </div>
      <ResourceFormDialog
        open={dialing}
        onClose={() => setDialing(false)}
        title="Start a WhatsApp call"
        description="Uses your microphone. If the customer hasn't allowed calls yet, they get a request to allow them instead."
        submitLabel="Call"
        onSubmit={(v) => {
          const phone = typeof v.phone === "string" ? v.phone.trim() : ""
          const contactId = typeof v.contact_id === "string" ? v.contact_id.trim() : ""
          if (!phone && !contactId) {
            toast.error("Enter a phone number or a contact ID")
            return Promise.reject(new Error("missing callee"))
          }
          // The call panel takes over from here (mic prompt, ringing, controls).
          void manager.startCall({ contactId: contactId || undefined, phone: phone || undefined, contactPhone: phone || undefined })
          return Promise.resolve()
        }}
        fields={[
          { name: "phone", label: "Phone number", type: "tel", placeholder: "+15550102030", full: true },
          { name: "contact_id", label: "Or contact ID", full: true },
        ]}
      />
    </>
  )
}
