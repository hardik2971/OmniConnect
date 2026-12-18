"use client"

import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { MoreHorizontal, Pencil, Plus, Unplug } from "lucide-react"
import { botApi } from "@/api/automations.api"
import { phoneLinesApi, voiceBotsApi, type PhoneLine } from "@/api/phone.api"
import { CallsNav } from "@/components/calling/calls-nav"
import { CallMinutes } from "@/components/calling/call-minutes"
import { confirm } from "@/components/shared/confirm"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { ResourceFormDialog, type FieldDef } from "@/components/shared/resource-form"
import { Badge, StatusBadge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Menu } from "@/components/ui/menu"
import { useMutate } from "@/hooks/use-mutate"
import { T, useT } from "@/lib/i18n"

type Values = Record<string, unknown>

/** "Who answers" holds `bot:<id>` (a voice bot) or `flow:<id>` (a voice flow). */
function answerer(v: unknown): { voice_bot_id: string | null; bot_flow_id: string | null } {
  const [kind, id] = String(v ?? "").split(":")
  return { voice_bot_id: kind === "bot" && id ? id : null, bot_flow_id: kind === "flow" && id ? id : null }
}

export function PhoneLinesView() {
  const t = useT()
  const [editing, setEditing] = useState<PhoneLine | "new" | null>(null)
  const q = useQuery({ queryKey: ["phone", "lines"], queryFn: phoneLinesApi.list })
  const bots = useQuery({ queryKey: ["voice-bots", "names"], queryFn: voiceBotsApi.names })
  const flows = useQuery({ queryKey: ["bot-flows", "voice"], queryFn: () => botApi.list({ per_page: 100, trigger_type: "phone_call" }) })
  const inv = { invalidate: [["phone", "lines"], ["voice-bots"]] }
  const connect = useMutate((v: Values) => phoneLinesApi.connect({ account_sid: String(v.account_sid).trim(), auth_token: String(v.auth_token).trim(), number: String(v.number), name: v.name ? String(v.name) : undefined, voice_bot_id: answerer(v.answerer).voice_bot_id, record_calls: !!v.record_calls }).then((l) => (answerer(v.answerer).bot_flow_id ? phoneLinesApi.update(l.id, { bot_flow_id: answerer(v.answerer).bot_flow_id }) : l)), { success: "Number connected", ...inv })
  const update = useMutate((v: Values & { id: string }) => phoneLinesApi.update(v.id, { name: String(v.name), ...answerer(v.answerer), record_calls: !!v.record_calls }), { success: "Saved", ...inv })
  const disconnect = useMutate((id: string) => phoneLinesApi.disconnect(id), { success: "Number disconnected", ...inv })
  const bot: FieldDef = {
    name: "answerer",
    label: "Who answers",
    type: "select",
    full: true,
    options: [
      ...(bots.data ?? []).map((b) => ({ value: `bot:${b.id}`, label: b.name })),
      ...(flows.data?.items ?? []).map((f) => ({ value: `flow:${f.id}`, label: `${f.name} (voice flow)` })),
    ],
    hint: "A voice bot, or a voice flow with menus and transfers. Without one, callers hear that you can't take the call.",
  }
  const record: FieldDef = { name: "record_calls", label: "Record calls on this number", type: "switch", full: true, defaultValue: false, hint: "Recordings are kept in your Twilio account and played here. In many places you must tell callers that calls are recorded, for example in the bot's greeting." }
  const line = editing && editing !== "new" ? editing : null
  return (
    <>
      <PageHeader
        title="Phone numbers"
        description="Numbers from your Twilio account that voice bots answer and call from."
        actions={
          <Button onClick={() => setEditing("new")}>
            <Plus /> Connect a number
          </Button>
        }
      />
      <CallsNav />
      <CallMinutes className="mb-6" />
      <DataTable<PhoneLine>
        rows={q.data ?? []}
        rowKey={(l) => l.id}
        loading={q.isLoading}
        error={q.error}
        onRetry={() => q.refetch()}
        empty={{ title: "No phone numbers yet", description: "Buy a number that can make calls at twilio.com, then connect it here." }}
        columns={[
          {
            key: "name",
            header: "Number",
            cell: (l) => (
              <div className="min-w-0">
                <p className="truncate font-medium">{l.name}</p>
                <p className="text-xs text-muted tabular-nums">{l.number}</p>
              </div>
            ),
          },
          { key: "bot", header: "Who answers", hideOnMobile: true, cell: (l) => l.bot_flow_name ?? l.voice_bot_name ?? <span className="text-muted">{t("Nobody")}</span> },
          {
            key: "status",
            header: "Status",
            cell: (l) => (
              <span className="flex flex-wrap items-center gap-1.5">
                <StatusBadge status={l.is_answering ? "answering" : "not answering"} />
                {l.record_calls && (
                  <Badge tone="info">
                    <T>Recording calls</T>
                  </Badge>
                )}
              </span>
            ),
          },
          {
            key: "actions",
            header: <span className="sr-only">Actions</span>,
            className: "text-right",
            cell: (l) => (
              <Menu
                portal
                trigger={(m) => (
                  <Button variant="ghost" size="icon-sm" aria-label="Actions" {...m}>
                    <MoreHorizontal />
                  </Button>
                )}
                items={[
                  { label: "Edit", icon: <Pencil />, onSelect: () => setEditing(l) },
                  {
                    label: "Disconnect",
                    icon: <Unplug />,
                    danger: true,
                    onSelect: async () => {
                      if (await confirm({ title: t("Disconnect {name}?", { name: l.number }), description: "Bots stop answering it and voice campaigns on it pause. The number stays in your Twilio account, and past calls stay here.", danger: true, confirmLabel: "Disconnect" })) disconnect.mutate(l.id)
                    },
                  },
                ]}
              />
            ),
          },
        ]}
      />
      {editing && (
        <ResourceFormDialog
          open
          onClose={() => setEditing(null)}
          title={line ? "Edit number" : "Connect a number"}
          description={line ? line.number : "You find the account SID and the auth token on the first page of your Twilio console. Both are stored encrypted."}
          submitLabel={line ? "Save" : "Connect"}
          initial={line ? { name: line.name, answerer: line.bot_flow_id ? `flow:${line.bot_flow_id}` : line.voice_bot_id ? `bot:${line.voice_bot_id}` : "", record_calls: line.record_calls } : undefined}
          onSubmit={(v) => (line ? update.mutateAsync({ ...v, id: line.id }) : connect.mutateAsync(v))}
          fields={
            line
              ? [{ name: "name", label: "Name", required: true, full: true, max: 100 }, bot, record]
              : [
                  { name: "account_sid", label: "Account SID", required: true, full: true, placeholder: "AC…" },
                  { name: "auth_token", label: "Auth token", type: "password", required: true, full: true },
                  { name: "number", label: "Phone number", type: "tel", required: true, placeholder: "+14155550123" },
                  { name: "name", label: "Name", max: 100, placeholder: "Front desk" },
                  bot,
                  record,
                ]
          }
        />
      )}
    </>
  )
}
