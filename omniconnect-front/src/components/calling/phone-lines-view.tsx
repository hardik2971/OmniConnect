"use client"

import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { ChevronDown, MoreHorizontal, Pencil, Plus, Settings2, Unplug } from "lucide-react"
import { botApi } from "@/api/automations.api"
import { phoneLinesApi, voiceBotsApi, type PhoneLine, type PhoneProvider } from "@/api/phone.api"
import { usersApi } from "@/api/settings.api"
import { CallsNav } from "@/components/calling/calls-nav"
import { CallMinutes } from "@/components/calling/call-minutes"
import { ExotelSetupDialog } from "@/components/calling/exotel-setup-dialog"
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

const strings = (v: unknown) => (Array.isArray(v) ? v.map(String) : [])

/** Who an Exotel number rings, from the form. */
function ringSettings(v: Values) {
  return { forward_numbers: strings(v.forward_numbers), forward_user_ids: strings(v.forward_user_ids), business_hours_only: !!v.business_hours_only }
}

const PROVIDER_LABEL: Record<PhoneProvider, string> = { twilio: "Twilio", exotel: "Exotel" }

export function PhoneLinesView() {
  const t = useT()
  const [editing, setEditing] = useState<PhoneLine | PhoneProvider | null>(null)
  const [setup, setSetup] = useState<PhoneLine | null>(null)
  const q = useQuery({ queryKey: ["phone", "lines"], queryFn: phoneLinesApi.list })
  const bots = useQuery({ queryKey: ["voice-bots", "names"], queryFn: voiceBotsApi.names })
  const flows = useQuery({ queryKey: ["bot-flows", "voice"], queryFn: () => botApi.list({ per_page: 100, trigger_type: "phone_call" }) })
  const team = useQuery({ queryKey: ["users", "names"], queryFn: usersApi.names })
  const inv = { invalidate: [["phone", "lines"], ["voice-bots"]] }
  const connect = useMutate((v: Values) => phoneLinesApi.connect({ account_sid: String(v.account_sid).trim(), auth_token: String(v.auth_token).trim(), number: String(v.number), name: v.name ? String(v.name) : undefined, voice_bot_id: answerer(v.answerer).voice_bot_id, record_calls: !!v.record_calls }).then((l) => (answerer(v.answerer).bot_flow_id ? phoneLinesApi.update(l.id, { bot_flow_id: answerer(v.answerer).bot_flow_id }) : l)), { success: "Number connected", ...inv })
  const connectExotel = useMutate(
    (v: Values) =>
      phoneLinesApi.connectExotel({ api_key: String(v.api_key).trim(), api_token: String(v.api_token).trim(), account_sid: String(v.account_sid).trim(), subdomain: String(v.subdomain), number: String(v.number), name: v.name ? String(v.name) : undefined, record_calls: !!v.record_calls, ...ringSettings(v) }),
    { success: "Number connected", ...inv, onSuccess: (l: PhoneLine) => setSetup(l) },
  )
  const update = useMutate((v: Values & { id: string }) => phoneLinesApi.update(v.id, { name: String(v.name), ...answerer(v.answerer), record_calls: !!v.record_calls }), { success: "Saved", ...inv })
  const updateExotel = useMutate((v: Values & { id: string }) => phoneLinesApi.update(v.id, { name: String(v.name), record_calls: !!v.record_calls, ...ringSettings(v) }), { success: "Saved", ...inv })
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
  const exotelRing: FieldDef[] = [
    { name: "forward_numbers", label: "Phone numbers to ring", type: "chips", placeholder: "+919812345678", hint: "Incoming calls ring these numbers one after the other, with their country code." },
    { name: "forward_user_ids", label: "Teammates to ring", type: "multiselect", options: (team.data ?? []).map((u) => ({ value: u.id, label: u.name })), hint: "Each teammate is rung on the phone number in their own profile." },
    { name: "business_hours_only", label: "Only during working hours", type: "switch", full: true, defaultValue: false, hint: "Outside the working hours set in Settings nobody is rung, and Exotel goes on as if nobody answered." },
    { name: "record_calls", label: "Record calls on this number", type: "switch", full: true, defaultValue: false, hint: "Exotel records the calls and they are played here. In many places you must tell callers that calls are recorded." },
  ]
  const exotelKeys: FieldDef[] = [
    { name: "api_key", label: "API key", required: true, full: true },
    { name: "api_token", label: "API token", type: "password", required: true, full: true },
    { name: "account_sid", label: "Account SID", required: true },
    { name: "subdomain", label: "Region", type: "select", required: true, defaultValue: "api.exotel.com", options: [{ value: "api.exotel.com", label: "Singapore (api.exotel.com)" }, { value: "api.in.exotel.com", label: "Mumbai (api.in.exotel.com)" }] },
    { name: "number", label: "ExoPhone", type: "tel", required: true, placeholder: "+918047112345" },
    { name: "name", label: "Name", max: 100, placeholder: "Sales line" },
  ]
  const line = editing && typeof editing === "object" ? editing : null
  const provider: PhoneProvider = line ? line.provider : editing === "exotel" ? "exotel" : "twilio"
  const fields: FieldDef[] =
    provider === "exotel"
      ? line
        ? [{ name: "name", label: "Name", required: true, full: true, max: 100 }, ...exotelRing]
        : [...exotelKeys, ...exotelRing]
      : line
        ? [{ name: "name", label: "Name", required: true, full: true, max: 100 }, bot, record]
        : [
            { name: "account_sid", label: "Account SID", required: true, full: true, placeholder: "AC…" },
            { name: "auth_token", label: "Auth token", type: "password", required: true, full: true },
            { name: "number", label: "Phone number", type: "tel", required: true, placeholder: "+14155550123" },
            { name: "name", label: "Name", max: 100, placeholder: "Front desk" },
            bot,
            record,
          ]
  const initial = line
    ? line.provider === "exotel"
      ? { name: line.name, record_calls: line.record_calls, ...(line.settings ?? {}) }
      : { name: line.name, answerer: line.bot_flow_id ? `flow:${line.bot_flow_id}` : line.voice_bot_id ? `bot:${line.voice_bot_id}` : "", record_calls: line.record_calls }
    : undefined
  const ringCount = (l: PhoneLine) => (l.settings?.forward_numbers.length ?? 0) + (l.settings?.forward_user_ids.length ?? 0)
  return (
    <>
      <PageHeader
        title="Phone numbers"
        description="Numbers from your Twilio account that voice bots answer and call from, and Exotel numbers that ring your team's phones."
        actions={
          <Menu
            trigger={(m) => (
              <Button {...m}>
                <Plus /> Connect a number <ChevronDown />
              </Button>
            )}
            items={[
              { label: "Twilio number", onSelect: () => setEditing("twilio") },
              { label: "Exotel number", onSelect: () => setEditing("exotel") },
            ]}
          />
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
        empty={{ title: "No phone numbers yet", description: "Buy a number that can make calls at twilio.com or an ExoPhone at exotel.com, then connect it here." }}
        columns={[
          {
            key: "name",
            header: "Number",
            cell: (l) => (
              <div className="min-w-0">
                <p className="flex items-center gap-1.5 truncate font-medium">
                  {l.name}
                  <Badge tone="neutral">{PROVIDER_LABEL[l.provider] ?? l.provider}</Badge>
                </p>
                <p className="text-xs text-muted tabular-nums">{l.number}</p>
              </div>
            ),
          },
          {
            key: "bot",
            header: "Who answers",
            hideOnMobile: true,
            cell: (l) =>
              l.provider === "exotel" ? (
                ringCount(l) ? (
                  t("Rings {count} phones", { count: ringCount(l) })
                ) : (
                  <span className="text-muted">{t("Nobody")}</span>
                )
              ) : (
                (l.bot_flow_name ?? l.voice_bot_name ?? <span className="text-muted">{t("Nobody")}</span>)
              ),
          },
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
                  ...(l.provider === "exotel" ? [{ label: "Exotel setup", icon: <Settings2 />, onSelect: () => setSetup(l) }] : []),
                  {
                    label: "Disconnect",
                    icon: <Unplug />,
                    danger: true,
                    onSelect: async () => {
                      const description =
                        l.provider === "exotel"
                          ? "Calls stop being logged here and your keys are removed. The number and its App Bazaar flow stay in your Exotel account, and past calls stay here."
                          : "Bots stop answering it and voice campaigns on it pause. The number stays in your Twilio account, and past calls stay here."
                      if (await confirm({ title: t("Disconnect {name}?", { name: l.number }), description, danger: true, confirmLabel: "Disconnect" })) disconnect.mutate(l.id)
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
          title={line ? "Edit number" : provider === "exotel" ? "Connect an Exotel number" : "Connect a Twilio number"}
          description={
            line
              ? line.provider === "exotel"
                ? t("{number}. Exotel numbers ring your team's phones; voice bots, voice flows and voice campaigns work only with Twilio numbers.", { number: line.number })
                : line.number
              : provider === "exotel"
                ? "You find the API key, the API token and the account SID in Settings, API settings of the Exotel dashboard. They are stored encrypted. Exotel numbers ring your team's phones; voice bots, voice flows and voice campaigns work only with Twilio numbers."
                : "You find the account SID and the auth token on the first page of your Twilio console. Both are stored encrypted."
          }
          submitLabel={line ? "Save" : "Connect"}
          initial={initial}
          onSubmit={(v) => (line ? (line.provider === "exotel" ? updateExotel : update).mutateAsync({ ...v, id: line.id }) : (provider === "exotel" ? connectExotel : connect).mutateAsync(v))}
          fields={fields}
        />
      )}
      {setup && <ExotelSetupDialog line={setup} onClose={() => setSetup(null)} />}
    </>
  )
}
