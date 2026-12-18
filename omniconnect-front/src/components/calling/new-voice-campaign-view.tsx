"use client"

import { useState } from "react"
import Link from "next/link"
import { useRouter, useSearchParams } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { toast } from "sonner"
import { phoneLinesApi, twilioLines, voiceBotsApi, voiceCampaignsApi, type VoiceCampaign, type VoiceCampaignBody } from "@/api/phone.api"
import { AudienceFields, type AudienceDraft } from "@/components/campaigns/audience-fields"
import { PageHeader } from "@/components/shared/page-header"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { Button, buttonClass } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Field, Input, Select, Textarea } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { Checkbox } from "@/components/ui/switch"
import { useMutate } from "@/hooks/use-mutate"
import { contactTextProblem, fillSample } from "@/lib/contact-text"
import { T, translate, useI18n, useT } from "@/lib/i18n"
import { cn } from "@/lib/utils"

/** Monday to Sunday, short. */
export const dayNames = (language: string) => Array.from({ length: 7 }, (_, i) => new Intl.DateTimeFormat(language, { weekday: "short", timeZone: "UTC" }).format(new Date(Date.UTC(2024, 0, 1 + i))))

const AUDIENCES: { value: AudienceDraft["audience_type"]; label: string }[] = [
  { value: "segment", label: "A segment" },
  { value: "tags", label: "Contacts with tags" },
  { value: "contact_list", label: "Hand-picked contacts" },
  { value: "all_contacts", label: "Everyone who allows campaigns" },
]

/** The form values of an existing campaign, for a copy. The start time is left empty: it is usually past. */
const fromCampaign = (c: VoiceCampaign, name: string) => ({
  name: name.slice(0, 100),
  bot: c.voice_bot_id ?? "",
  line: c.phone_line_id ?? "",
  opening: c.opening,
  goal: c.goal ?? "",
  voicemail: c.voicemail_text ?? "",
  at: "",
  speed: String(c.calls_per_minute),
  tries: String(c.max_attempts),
  wait: String(c.retry_minutes),
  from: c.call_from.slice(0, 5),
  to: c.call_to.slice(0, 5),
})

export function NewVoiceCampaignView() {
  const t = useT()
  const router = useRouter()
  const language = useI18n((s) => s.language)
  // ?from=<id>: a copy of that campaign. Its settings and audience are copied; its calls and results are not.
  const from = useSearchParams().get("from") ?? ""
  const source = useQuery({ queryKey: ["voice-campaigns", from], queryFn: () => voiceCampaignsApi.get(from), enabled: !!from })
  const bots = useQuery({ queryKey: ["voice-bots", "names"], queryFn: voiceBotsApi.names })
  const lines = useQuery({ queryKey: ["phone", "lines"], queryFn: phoneLinesApi.list, select: twilioLines })
  const [who, setWho] = useState<AudienceDraft>({ audience_type: "segment", segment_id: "", tag_ids: [], contact_ids: [] })
  const [v, setV] = useState({ name: "", bot: "", line: "", opening: "", goal: "", voicemail: "", at: "", speed: "5", tries: "2", wait: "60", from: "09:00", to: "18:00" })
  const [days, setDays] = useState([1, 2, 3, 4, 5])
  const [consent, setConsent] = useState(false)
  const [tried, setTried] = useState(false)
  const set = (patch: Partial<typeof v>) => setV((x) => ({ ...x, ...patch }))
  const [copied, setCopied] = useState("")
  // Filled once, as soon as the campaign to copy has loaded (state adjusted while rendering, not in an effect).
  const c = source.data
  if (c && copied !== c.id) {
    setCopied(c.id)
    setV(fromCampaign(c, t("Copy of {name}", { name: c.name })))
    setDays(c.call_days)
    setWho({ audience_type: c.audience?.audience_type ?? "segment", segment_id: c.audience?.segment_id ?? "", tag_ids: c.audience?.tag_ids ?? [], contact_ids: c.audience?.contact_ids ?? [] })
  }
  const line = lines.data?.find((l) => l.id === v.line) ?? (lines.data?.length === 1 ? lines.data[0] : undefined)

  const bad = {
    name: !v.name.trim() ? "Give it a name" : undefined,
    bot: !v.bot ? "Choose a voice bot" : undefined,
    line: !line ? "Choose a number" : undefined,
    opening: !v.opening.trim() ? "Write the first sentence" : (contactTextProblem(v.opening) ?? undefined),
    voicemail: v.voicemail.trim() ? (contactTextProblem(v.voicemail) ?? undefined) : undefined,
    who:
      (who.audience_type === "segment" && !who.segment_id) || (who.audience_type === "tags" && !who.tag_ids.length) || (who.audience_type === "contact_list" && !who.contact_ids.length)
        ? "Choose who to call"
        : undefined,
    hours: v.from < "08:00" || v.to > "21:00" || v.to <= v.from ? "Calls are possible between 08:00 and 21:00" : undefined,
    days: !days.length ? "Choose at least one day" : undefined,
    consent: !consent ? "Confirm this before you start" : undefined,
  }
  const err = (k: keyof typeof bad) => (tried ? bad[k] : undefined)

  const create = useMutate(
    () => {
      const body: VoiceCampaignBody = {
        name: v.name.trim(),
        voice_bot_id: v.bot,
        phone_line_id: line!.id,
        opening: v.opening.trim(),
        goal: v.goal.trim() || null,
        voicemail_text: v.voicemail.trim() || null,
        scheduled_at: v.at ? new Date(v.at).toISOString() : null,
        calls_per_minute: Number(v.speed),
        max_attempts: Number(v.tries),
        retry_minutes: Number(v.wait),
        call_from: v.from,
        call_to: v.to,
        call_days: [...days].sort(),
        consent,
        audience_type: who.audience_type,
        segment_id: who.audience_type === "segment" ? who.segment_id : null,
        tag_ids: who.audience_type === "tags" ? who.tag_ids : undefined,
        contact_ids: who.audience_type === "contact_list" ? who.contact_ids : undefined,
      }
      return voiceCampaignsApi.create(body)
    },
    { success: (c) => (c.scheduled_at ? "Voice campaign scheduled" : "The first calls start within a minute"), invalidate: [["voice-campaigns"]], onSuccess: (c) => router.replace(`/calling/voice-campaigns/details?id=${c.id}`) },
  )

  if (bots.isLoading || lines.isLoading || source.isLoading) return <Skeleton className="h-96" />
  if (bots.error || lines.error || source.error) return <ErrorState error={bots.error ?? lines.error ?? source.error} onRetry={() => void Promise.all([bots.refetch(), lines.refetch(), from ? source.refetch() : null])} />
  if (!bots.data?.length || !lines.data?.length)
    return (
      <EmptyState
        title={bots.data?.length ? "Connect a phone number first" : "Add a voice bot first"}
        description="A voice campaign needs a connected phone number and a voice bot."
        action={
          <Link href="/calling/voice-campaigns" className={buttonClass("outline")}>
            <T>Back to voice campaigns</T>
          </Link>
        }
      />
    )

  return (
    <>
      <PageHeader
        back="/calling/voice-campaigns"
        title={from ? "Copy of a voice campaign" : "New voice campaign"}
        description={from ? "Settings and audience are copied. Nobody is called until you start it, and the people are worked out again then." : "The bot calls each person, says your first sentence and talks with them."}
      />
      <form
        className="max-w-3xl space-y-6"
        onSubmit={(e) => {
          e.preventDefault()
          setTried(true)
          if (Object.values(bad).some(Boolean)) toast.error(translate("Some fields still need an answer."))
          else create.mutate(undefined)
        }}
      >
        <Card>
          <CardHeader title="The call" />
          <CardBody className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <Field label="Campaign name" htmlFor="vc-name" required error={err("name")} className="sm:col-span-2" hint="Only you see this.">
              <Input id="vc-name" maxLength={100} value={v.name} onChange={(e) => set({ name: e.target.value })} />
            </Field>
            <Field label="Voice bot" htmlFor="vc-bot" required error={err("bot")}>
              <Select id="vc-bot" value={v.bot} onChange={(e) => set({ bot: e.target.value })}>
                <option value="">Choose…</option>
                {bots.data.map((b) => (
                  <option key={b.id} value={b.id}>
                    {b.name}
                  </option>
                ))}
              </Select>
            </Field>
            <Field label="Call from" htmlFor="vc-line" required error={err("line")}>
              <Select id="vc-line" value={line?.id ?? ""} onChange={(e) => set({ line: e.target.value })}>
                <option value="">Choose…</option>
                {lines.data.map((l) => (
                  <option key={l.id} value={l.id}>
                    {`${l.name} (${l.number})`}
                  </option>
                ))}
              </Select>
            </Field>
            <Field
              label="First sentence"
              htmlFor="vc-opening"
              required
              error={err("opening")}
              className="sm:col-span-2"
              hint={v.opening.includes("{{") && !contactTextProblem(v.opening) ? t("Sounds like: {text}", { text: fillSample(v.opening) }) : t("Say who is calling and that it is automated. {field} becomes the first name.", { field: "{{contact.first_name}}" })}
            >
              <Textarea id="vc-opening" maxLength={500} value={v.opening} onChange={(e) => set({ opening: e.target.value })} />
            </Field>
            <Field label="Goal" htmlFor="vc-goal" className="sm:col-span-2" hint="What the bot should find out or arrange in this call.">
              <Textarea id="vc-goal" maxLength={2000} value={v.goal} onChange={(e) => set({ goal: e.target.value })} />
            </Field>
            <Field label="Text for voicemail" htmlFor="vc-voicemail" error={err("voicemail")} className="sm:col-span-2" hint="Spoken after the beep. Left empty, the bot hangs up.">
              <Textarea id="vc-voicemail" maxLength={500} value={v.voicemail} onChange={(e) => set({ voicemail: e.target.value })} />
            </Field>
          </CardBody>
        </Card>
        <Card>
          <CardHeader title="Who to call" description="People who switched off campaigns are never called." />
          <CardBody className="space-y-4">
            <Field label="Audience" htmlFor="vc-audience" error={err("who")}>
              <Select id="vc-audience" value={who.audience_type} onChange={(e) => setWho({ ...who, audience_type: e.target.value as AudienceDraft["audience_type"] })}>
                {AUDIENCES.map((a) => (
                  <option key={a.value} value={a.value}>
                    {a.label}
                  </option>
                ))}
              </Select>
            </Field>
            <AudienceFields value={who} onChange={(patch) => setWho({ ...who, ...patch })} />
          </CardBody>
        </Card>
        <Card>
          <CardHeader title="When to call" description="In the time zone of your workspace. Outside these hours the campaign waits." />
          <CardBody className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <Field label="Days" error={err("days")} className="sm:col-span-2">
              <div className="flex flex-wrap gap-2" role="group" aria-label="Days">
                {dayNames(language).map((name, i) => {
                  const on = days.includes(i + 1)
                  return (
                    <button
                      key={i}
                      type="button"
                      aria-pressed={on}
                      onClick={() => setDays(on ? days.filter((x) => x !== i + 1) : [...days, i + 1])}
                      className={cn("min-w-12 rounded-full border px-3 py-1 text-sm transition-colors pointer-coarse:py-2.5", on ? "border-primary bg-primary-soft text-fg" : "border-border text-muted hover:border-primary/40")}
                    >
                      {name}
                    </button>
                  )
                })}
              </div>
            </Field>
            <Field label="From" htmlFor="vc-from" error={err("hours")}>
              <Input id="vc-from" type="time" min="08:00" max="21:00" value={v.from} onChange={(e) => set({ from: e.target.value })} />
            </Field>
            <Field label="Until" htmlFor="vc-to">
              <Input id="vc-to" type="time" min="08:00" max="21:00" value={v.to} onChange={(e) => set({ to: e.target.value })} />
            </Field>
            <Field label="Start" htmlFor="vc-at" hint="Optional. Without it the campaign starts right away.">
              <Input id="vc-at" type="datetime-local" value={v.at} onChange={(e) => set({ at: e.target.value })} />
            </Field>
            <Field label="Calls a minute" htmlFor="vc-speed" hint="Slower is safer for a new number.">
              <Input id="vc-speed" type="number" min={1} max={30} value={v.speed} onChange={(e) => set({ speed: e.target.value })} />
            </Field>
            <Field label="Tries for each person" htmlFor="vc-tries">
              <Select id="vc-tries" value={v.tries} onChange={(e) => set({ tries: e.target.value })}>
                {["1", "2", "3"].map((n) => (
                  <option key={n} value={n}>
                    {n}
                  </option>
                ))}
              </Select>
            </Field>
            {v.tries !== "1" && (
              <Field label="Minutes until the next try" htmlFor="vc-wait">
                <Input id="vc-wait" type="number" min={15} max={1440} value={v.wait} onChange={(e) => set({ wait: e.target.value })} />
              </Field>
            )}
          </CardBody>
        </Card>
        <Card>
          <CardBody className="space-y-2">
            <label className="flex cursor-pointer items-start gap-3 text-sm">
              <Checkbox checked={consent} onCheckedChange={setConsent} label="These people agreed to automated calls" />
              <span>
                <span className="block font-medium">
                  <T>These people agreed to automated calls from us</T>
                </span>
                <span className="block text-muted">
                  <T>Calling without consent is against the law in many countries, and Twilio can close your account for it.</T>
                </span>
              </span>
            </label>
            {err("consent") && (
              <p role="alert" className="text-xs text-danger">
                {t(bad.consent!)}
              </p>
            )}
          </CardBody>
        </Card>
        <div className="flex justify-end">
          <Button type="submit" loading={create.isPending}>
            {v.at ? "Schedule campaign" : "Start calling"}
          </Button>
        </div>
      </form>
    </>
  )
}
