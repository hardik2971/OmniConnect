"use client"

import { useMemo, useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { PhoneOutgoing } from "lucide-react"
import { aiChatbotsApi } from "@/api/ai-chatbots.api"
import { phoneCallsApi, phoneLinesApi, twilioLines, voiceBotsApi, type VoiceBot } from "@/api/phone.api"
import { CallsNav } from "@/components/calling/calls-nav"
import { PhoneCallDialog } from "@/components/calling/phone-calls-view"
import { CrudSection } from "@/components/shared/crud-page"
import { PageHeader } from "@/components/shared/page-header"
import { ResourceFormDialog, type FieldDef } from "@/components/shared/resource-form"
import { StatusBadge } from "@/components/ui/badge"
import { Select } from "@/components/ui/input"
import { useMutate } from "@/hooks/use-mutate"
import { T, useT } from "@/lib/i18n"
import { formatNumber } from "@/lib/utils"

type Values = Record<string, unknown>

/** How much the wording varies. A slider is not one of the form's field types, so three steps are offered. */
const CREATIVITY = [
  { value: "0.2", label: "Precise: keeps to the same wording" },
  { value: "0.4", label: "Balanced" },
  { value: "0.7", label: "Creative: varies the wording more" },
]
/** The step closest to a stored value. */
const creativityStep = (t: number) => CREATIVITY.reduce((best, c) => (Math.abs(Number(c.value) - t) < Math.abs(Number(best.value) - t) ? c : best)).value

const toBody = (v: Values): Values => ({ ...v, ai_chatbot_id: v.ai_chatbot_id || null, transfer_number: v.transfer_number || null, max_minutes: Number(v.max_minutes) || 5, temperature: Number(v.temperature ?? 0.4) })

export function VoiceBotsView() {
  const t = useT()
  const voices = useQuery({ queryKey: ["phone", "voices"], queryFn: voiceBotsApi.voices, staleTime: Infinity })
  const ais = useQuery({ queryKey: ["ai-chatbots", "names"], queryFn: aiChatbotsApi.names })
  const lines = useQuery({ queryKey: ["phone", "lines"], queryFn: phoneLinesApi.list, select: twilioLines })
  const [testing, setTesting] = useState<VoiceBot | null>(null)
  const [call, setCall] = useState<string | null>(null)
  const [status, setStatus] = useState("")
  const test = useMutate((v: { phone_line_id: string; voice_bot_id: string; to: string }) => phoneCallsApi.test(v), {
    success: "Calling now",
    invalidate: [["phone", "calls"]],
    onSuccess: (c) => {
      setTesting(null)
      setCall(c.id)
    },
  })
  const fields = useMemo<FieldDef[]>(
    () => [
      { name: "name", label: "Name", required: true, max: 100 },
      {
        name: "voice",
        label: "Voice and language",
        type: "select",
        required: true,
        options: (voices.data ?? []).map((v) => ({ value: v.id, label: `${v.name}, ${t(v.language_name)}, ${t(v.sound === "female" ? "female voice" : "male voice")}` })),
      },
      { name: "greeting", label: "First sentence", type: "textarea", required: true, full: true, max: 500, placeholder: "Hello {{contact.first_name}}, this is the automated assistant of…", hint: "Say that it is an automated assistant: many countries require it. For incoming calls only; a voice campaign has its own first sentence." },
      { name: "instructions", label: "What should it do?", type: "textarea", required: true, full: true, max: 4000, placeholder: "Answer questions about our opening hours and prices. Offer to book a visit.", hint: "Write it like a note for a new colleague. It keeps answers short by itself." },
      { name: "ai_chatbot_id", label: "Knowledge from", type: "select", options: (ais.data ?? []).map((a) => ({ value: a.id, label: a.name })), hint: "Uses the knowledge base of this AI chatbot." },
      { name: "transfer_number", label: "Connect people with", type: "tel", placeholder: "+14155550123", hint: "Called when someone asks for a person. Without it the bot says nobody is free." },
      { name: "temperature", label: "Creativity", type: "select", required: true, defaultValue: "0.4", options: CREATIVITY, hint: "Some AI models ignore this." },
      { name: "max_minutes", label: "Longest call, in minutes", type: "number", required: true, min: 1, max: 15, defaultValue: 5 },
      { name: "is_active", label: "Switched on", type: "switch", defaultValue: true },
    ],
    [voices.data, ais.data, t],
  )
  const hasLine = !!lines.data?.length
  return (
    <>
      <PageHeader title="Voice bots" description="Bots that talk on the phone: they take calls to your numbers and make calls for voice campaigns." />
      <CallsNav />
      {lines.data && !hasLine && (
        <p className="mb-4 rounded-lg bg-info-soft px-3 py-2 text-sm">
          <T>No phone number is connected yet. Bots can speak once an owner or administrator adds one under Phone numbers.</T>
        </p>
      )}
      <CrudSection<VoiceBot>
        queryKey={["voice-bots"]}
        api={voiceBotsApi}
        entity="Voice bot"
        formSize="lg"
        fields={fields}
        toForm={(b) => ({ ...b, ai_chatbot_id: b.ai_chatbot_id ?? "", transfer_number: b.transfer_number ?? "", temperature: creativityStep(b.temperature ?? 0.4) })}
        filters={{ is_active: status === "" ? undefined : status === "active" ? 1 : 0 }}
        toolbar={
          <Select aria-label="Status" value={status} onChange={(e) => setStatus(e.target.value)} className="h-9 w-36">
            <option value="">Any status</option>
            <option value="active">Active</option>
            <option value="inactive">Switched off</option>
          </Select>
        }
        toBody={toBody}
        rowActions={(b) => [{ label: "Try it on your phone", icon: <PhoneOutgoing />, onSelect: () => setTesting(b), hidden: !hasLine }]}
        empty={status ? { title: "No voice bots match" } : { title: "No voice bots yet", description: "Add one and say what it should do. You can try it on your own phone before customers hear it." }}
        columns={[
          {
            key: "name",
            header: "Voice bot",
            cell: (b) => (
              <div className="min-w-0">
                <p className="truncate font-medium">{b.name}</p>
                <p className="truncate text-xs text-muted">{`${b.voice_name}, ${t(b.language_name)}`}</p>
              </div>
            ),
          },
          { key: "numbers", header: "Answers on", hideOnMobile: true, cell: (b) => (b.numbers.length ? b.numbers.join(", ") : <span className="text-muted">{t("No number")}</span>) },
          { key: "calls", header: "Calls", hideOnMobile: true, cell: (b) => <span className="tabular-nums">{formatNumber(b.calls_count)}</span> },
          { key: "status", header: "Status", cell: (b) => <StatusBadge status={b.is_active ? "active" : "inactive"} /> },
        ]}
      />
      {testing && (
        <ResourceFormDialog
          open
          onClose={() => setTesting(null)}
          title={t("Try {name}", { name: testing.name })}
          description="The bot calls this phone now. Twilio charges it like any other call."
          submitLabel="Call me"
          onSubmit={(v) => test.mutateAsync({ voice_bot_id: testing.id, phone_line_id: String(v.phone_line_id), to: String(v.to) })}
          fields={[
            { name: "to", label: "Your phone number", type: "tel", required: true, full: true, placeholder: "+14155550123" },
            { name: "phone_line_id", label: "Call from", type: "select", required: true, full: true, defaultValue: lines.data?.[0]?.id, options: (lines.data ?? []).map((l) => ({ value: l.id, label: `${l.name} (${l.number})` })) },
          ]}
        />
      )}
      {call && <PhoneCallDialog id={call} onClose={() => setCall(null)} />}
    </>
  )
}
