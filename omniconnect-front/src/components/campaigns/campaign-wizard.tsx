"use client"

import { useEffect, useState } from "react"
import { useRouter, useSearchParams } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { AnimatePresence, motion } from "framer-motion"
import Link from "next/link"
import { Check, ChevronLeft, ChevronRight, Clock, FileCheck2, Filter, ImagePlus, PenLine, Rocket, Search, ShieldCheck, Shuffle, Sparkles, Tags, Users, UsersRound, X, Zap } from "lucide-react"
import { toast } from "sonner"
import { campaignsApi, type CampaignBody, type ReachSpec } from "@/api/campaigns.api"
import { uploadsApi } from "@/api/inbox.api"
import { segmentsApi, tagsApi, attributeKeysApi } from "@/api/contacts.api"
import { messageTemplatesApi } from "@/api/templates.api"
import { dripsApi, aiApi, type AiComplianceResult } from "@/api/automations.api"
import { emailTemplatesApi } from "@/api/email.api"
import { AI_NOT_CONFIGURED, isAiUnavailable, useAiStatus } from "@/hooks/use-ai-status"
import { Button, buttonClass } from "@/components/ui/button"
import { Card, CardBody } from "@/components/ui/card"
import { Field, Input, Select, Textarea } from "@/components/ui/input"
import { Switch } from "@/components/ui/switch"
import { Badge } from "@/components/ui/badge"
import { SkeletonRows } from "@/components/ui/skeleton"
import { PageHeader } from "@/components/shared/page-header"
import { EmptyState } from "@/components/shared/states"
import { AnimatedCounter } from "@/components/shared/animated-counter"
import { WhatsAppPreview } from "@/components/templates/whatsapp-preview"
import { TemplateValueFields, emptyValues, toTemplateVariables, valuesReady, type TemplateValues } from "@/components/templates/template-values"
import { AudienceFields } from "@/components/campaigns/audience-fields"
import { MessageComposer, exampleText } from "@/components/campaigns/message-composer"
import { ChannelPicker, FallbackList, channelMeta, reasonLabel } from "@/components/campaigns/campaign-channels"
import { ConnectWhatsAppNotice, useWhatsAppConnected } from "@/components/templates/channel-notice"
import { useDebounce } from "@/hooks/use-debounce"
import { contactTextProblem, wordings } from "@/lib/contact-text"
import { errorMessage } from "@/lib/http"
import { browserTimezone } from "@/lib/timezones"
import { T, useT } from "@/lib/i18n"
import { cn, formatNumber } from "@/lib/utils"
import type { CampaignChannelOption, MessageTemplate } from "@/types/models"

const STEPS = [
  { key: "basics", label: "Basics" },
  { key: "audience", label: "Audience" },
  { key: "message", label: "Message" },
  { key: "schedule", label: "Schedule" },
  { key: "review", label: "Review" },
] as const

type Audience = CampaignBody["audience_type"]

interface Draft {
  name: string
  campaign_type: "single_send" | "drip"
  drip_id: string
  audience_type: Audience
  segment_id: string
  tag_ids: string[]
  contact_ids: string[]
  /** An approved template, or a message written here for people who wrote in the last 24 hours. */
  reach_method: "template" | "session_message"
  template: MessageTemplate | null
  values: TemplateValues
  message_body: string
  schedule_type: "now" | "later"
  scheduled_at: string
  auto_retry_enabled: boolean
  /** "whatsapp" or a channel connection id: the channel tried first. */
  channel: string
  /** Channels tried next, in order. */
  fallbacks: string[]
  /** WhatsApp first: also move on when not delivered within this many minutes. */
  fallback_after_minutes: number | null
  /** WhatsApp template first: the text the other channels send (empty: the template's text). */
  other_text: string
  media: { id: string; url: string; name: string } | null
  /** On an email channel: the mail's subject, and (one-time campaigns) an email template. */
  email_subject: string
  email_template_id: string
}

const initial: Draft = {
  name: "",
  campaign_type: "single_send",
  drip_id: "",
  audience_type: "segment",
  segment_id: "",
  tag_ids: [],
  contact_ids: [],
  reach_method: "template",
  template: null,
  values: emptyValues([]),
  message_body: "",
  schedule_type: "now",
  scheduled_at: "",
  auto_retry_enabled: true,
  channel: "whatsapp",
  fallbacks: [],
  fallback_after_minutes: null,
  other_text: "",
  media: null,
  email_subject: "",
  email_template_id: "",
}

/**
 * Deep links prefill the wizard: `?type=drip&drip_id=<id>` (from Automations › Drips) picks the Drip type and that
 * drip; `?segment_id=<id>` targets a segment. Unknown values are ignored.
 */
function draftFromQuery(q: URLSearchParams): Draft {
  const dripId = q.get("drip_id") ?? ""
  const drip = q.get("type") === "drip" || !!dripId
  const segmentId = q.get("segment_id") ?? ""
  return { ...initial, campaign_type: drip ? "drip" : "single_send", drip_id: drip ? dripId : "", segment_id: segmentId }
}

const onWhatsApp = (d: Draft) => d.channel === "whatsapp"
const fallbacksOf = (d: Draft) => d.fallbacks.filter((k) => k !== d.channel)
/** A message written for this campaign: chosen on WhatsApp, and the only kind the other channels take. */
const isWritten = (d: Draft) => d.campaign_type === "single_send" && (!onWhatsApp(d) || d.reach_method === "session_message")
/** A WhatsApp template goes first and some other channel may follow: it needs text of its own. */
const needsOtherText = (d: Draft) => d.campaign_type === "single_send" && onWhatsApp(d) && !isWritten(d) && fallbacksOf(d).some((k) => k !== "whatsapp")
/** Some channel of the campaign is a mailbox: the mail needs a subject. */
const sendsEmail = (d: Draft, options: CampaignChannelOption[]) => [d.channel, ...fallbacksOf(d)].some((k) => options.find((o) => o.key === k)?.channel === "email")
const emailReady = (d: Draft, options: CampaignChannelOption[]) =>
  !sendsEmail(d, options) || !!d.email_subject.trim() || (d.campaign_type === "single_send" && !!d.email_template_id)

function audienceOf(d: Draft): ReachSpec {
  const fallbacks = fallbacksOf(d)
  return {
    audience_type: d.audience_type,
    segment_id: d.audience_type === "segment" ? d.segment_id || null : null,
    tag_ids: d.audience_type === "tags" ? d.tag_ids : undefined,
    contact_ids: d.audience_type === "contact_list" ? d.contact_ids : undefined,
    // Only a campaign on more than WhatsApp asks for counts per channel.
    ...(!onWhatsApp(d) || fallbacks.length
      ? d.campaign_type === "drip"
        ? { channel_connection_id: onWhatsApp(d) ? null : d.channel, fallback_channels: fallbacks, campaign_type: "drip" as const }
        : { channel_connection_id: onWhatsApp(d) ? null : d.channel, fallback_channels: fallbacks, reach_method: d.reach_method, message_template_id: isWritten(d) ? null : (d.template?.id ?? null) }
      : {}),
  }
}

function toBody(d: Draft): CampaignBody {
  const drip = d.campaign_type === "drip"
  const written = isWritten(d)
  const template = drip || written ? null : d.template
  const fallbacks = fallbacksOf(d)
  return {
    name: d.name.trim(),
    channel: onWhatsApp(d) ? "whatsapp" : undefined,
    channel_connection_id: onWhatsApp(d) ? null : d.channel,
    fallback_channels: fallbacks,
    fallback_after_minutes: !drip && onWhatsApp(d) && fallbacks.length ? d.fallback_after_minutes : null,
    media_upload_id: written ? (d.media?.id ?? null) : null,
    campaign_type: d.campaign_type,
    drip_id: drip ? d.drip_id || null : null,
    ...audienceOf(d),
    // Drips send their own step templates.
    reach_method: drip ? undefined : written ? "session_message" : d.reach_method,
    message_template_id: template?.id ?? null,
    template_language: template?.language,
    template_variables: template ? toTemplateVariables(template.components, d.values) : undefined,
    message_body: written ? d.message_body.trim() : needsOtherText(d) && d.other_text.trim() ? d.other_text.trim() : undefined,
    schedule_type: d.schedule_type,
    scheduled_at: d.schedule_type === "later" && d.scheduled_at ? new Date(d.scheduled_at).toISOString() : null,
    timezone: browserTimezone(),
    auto_retry_enabled: d.auto_retry_enabled,
    email_subject: d.email_subject.trim() || null,
    email_template_id: drip ? null : d.email_template_id || null,
  }
}

function OptionCard({ active, onClick, icon, title, body }: { active: boolean; onClick: () => void; icon: React.ReactNode; title: string; body: string }) {
  const t = useT()
  return (
    <motion.button
      type="button"
      whileHover={{ y: -2 }}
      whileTap={{ scale: 0.98 }}
      onClick={onClick}
      aria-pressed={active}
      className={cn(
        "relative flex flex-col gap-2 rounded-xl border p-4 text-left transition-colors",
        active ? "border-primary bg-primary-soft/50 shadow-[0_0_0_3px_color-mix(in_oklab,var(--primary)_15%,transparent)]" : "border-border bg-surface hover:border-primary/40",
      )}
    >
      <span className={cn("flex size-9 items-center justify-center rounded-lg [&_svg]:size-4", active ? "bg-primary text-primary-fg" : "bg-surface-2 text-muted")}>{icon}</span>
      <span className="font-medium">{t(title)}</span>
      <span className="text-[13px] text-muted">{t(body)}</span>
      {active && (
        <motion.span layoutId="opt-check" className="absolute right-3 top-3 flex size-5 items-center justify-center rounded-full bg-primary text-primary-fg">
          <Check className="size-3" />
        </motion.span>
      )}
    </motion.button>
  )
}

function audienceReady(d: Draft) {
  return (
    d.audience_type === "all_contacts" ||
    (d.audience_type === "segment" && !!d.segment_id) ||
    (d.audience_type === "tags" && d.tag_ids.length > 0) ||
    (d.audience_type === "contact_list" && d.contact_ids.length > 0)
  )
}

function AudienceCount({ draft }: { draft: Draft }) {
  const t = useT()
  const body = useDebounce(JSON.stringify(audienceOf(draft)), 400)
  const ready = audienceReady(draft)
  const q = useQuery({ queryKey: ["audience-count", body], queryFn: () => campaignsApi.audienceCounts(JSON.parse(body) as ReachSpec), enabled: ready })
  const c = q.data
  const written = isWritten(draft)
  const optedOut = c ? Math.max(0, c.audience_total - c.eligible_count - c.blocked_count - c.invalid_number_count) : 0
  return (
    <div className="lagoon-pattern rounded-xl p-5 text-white">
      <p className="text-sm text-lagoon-fg/80"><T>Will receive this campaign</T></p>
      <p className="mt-1 font-display text-4xl font-semibold tabular-nums">
        {!ready ? "—" : q.isLoading ? "…" : (
          <AnimatedCounter key={`${written}${c?.eligible_count}${c?.reachable_count}`} value={(c?.channels ? c.reachable_count : written ? c?.window_open_count : c?.eligible_count) ?? 0} />
        )}
      </p>
      {ready && c && (
        <div className="mt-3 space-y-1 text-[13px] text-lagoon-fg/80">
          <p>{t("{count} in this audience", { count: formatNumber(c.audience_total) })}</p>
          {c.channels && (
            <ul className="space-y-1 rounded-md bg-white/10 px-2 py-1.5 text-white">
              {c.channels.map((ch, i) => (
                <li key={ch.key} className="flex justify-between gap-2">
                  <span className="truncate">
                    {i + 1}. {ch.name ?? t("Removed channel")} <span className="text-lagoon-fg/70">({channelMeta(ch.channel).label})</span>
                  </span>
                  <span className="shrink-0 tabular-nums">
                    {ch.reason ? reasonLabel(ch.reason) : i === 0 ? formatNumber(ch.reachable_count) : `+${formatNumber(ch.new_count)}`}
                  </span>
                </li>
              ))}
            </ul>
          )}
          {c.channels && (c.consented_count ?? 0) > (c.reachable_count ?? 0) && (
            <p>{t("{count} can't be reached on these channels right now and will be skipped", { count: formatNumber((c.consented_count ?? 0) - (c.reachable_count ?? 0)) })}</p>
          )}
          {written && !c.channels && (
            <p className="rounded-md bg-white/10 px-2 py-1 text-white">
              {t("{count} of {total} wrote in the last 24 hours and can get this message now. The others are skipped.", { count: formatNumber(c.window_open_count), total: formatNumber(c.eligible_count) })}
            </p>
          )}
          {optedOut > 0 && <p>{t("{count} opted out of campaigns", { count: formatNumber(optedOut) })}</p>}
          {c.blocked_count > 0 && <p>{t("{count} blocked and will be skipped", { count: formatNumber(c.blocked_count) })}</p>}
          {c.invalid_number_count > 0 && <p>{t("{count} have an invalid or duplicate number and will be skipped", { count: formatNumber(c.invalid_number_count) })}</p>}
        </div>
      )}
      {q.error ? <p className="mt-2 text-xs text-lagoon-fg/80">{errorMessage(q.error)}</p> : null}
    </div>
  )
}

export function CampaignWizard() {
  const router = useRouter()
  const [step, setStep] = useState(0)
  const [dir, setDir] = useState(1)
  const query = useSearchParams()
  const [d, setD] = useState<Draft>(() => draftFromQuery(query))
  const [launching, setLaunching] = useState(false)
  const [checking, setChecking] = useState(false)
  const [compliance, setCompliance] = useState<AiComplianceResult | null>(null)
  const ai = useAiStatus()
  const t = useT()
  const set = (p: Partial<Draft>) => setD((x) => ({ ...x, ...p }))

  const segments = useQuery({ queryKey: ["segments", "all"], queryFn: () => segmentsApi.list({ per_page: 100 }) })
  const tags = useQuery({ queryKey: ["tags", "options"], queryFn: tagsApi.options })
  const connected = useWhatsAppConnected()
  const channelOptions = useQuery({ queryKey: ["campaigns", "channels"], queryFn: campaignsApi.channels })
  const options: CampaignChannelOption[] = channelOptions.data ?? []
  const primary = options.find((o) => o.key === d.channel)
  const [uploading, setUploading] = useState(false)
  const drips = useQuery({ queryKey: ["drips", "names"], queryFn: dripsApi.names, enabled: d.campaign_type === "drip" })
  const templates = useQuery({ queryKey: ["templates", "approved"], queryFn: () => messageTemplatesApi.list({ status: "APPROVED", per_page: 100 }) })
  const attrs = useQuery({ queryKey: ["attribute-keys", "names"], queryFn: attributeKeysApi.names })
  const email = sendsEmail(d, options)
  const emailTemplates = useQuery({ queryKey: ["email-templates", "options"], queryFn: () => emailTemplatesApi.list({ per_page: 100 }), enabled: email && d.campaign_type === "single_send" })
  const [tplSearch, setTplSearch] = useState("")

  const [example, setExample] = useState(0)
  const written = isWritten(d)

  useEffect(() => {
    // A new template invalidates the previous compliance verdict.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setCompliance(null)
  }, [d.template])

  const valid = [
    d.name.trim().length > 1 && ((onWhatsApp(d) || !!primary) && (d.campaign_type === "single_send" || !!d.drip_id)),
    audienceReady(d),
    emailReady(d, options) &&
    (d.campaign_type === "drip" ||
      (written
        ? (!!d.message_body.trim() || !!d.media) && !contactTextProblem(d.message_body)
        : !!d.template && valuesReady(d.template.components, d.values) && !contactTextProblem(d.other_text))),
    d.schedule_type === "now" || !!d.scheduled_at,
    true,
  ]

  const go = (to: number) => {
    setDir(to > step ? 1 : -1)
    setStep(to)
  }

  const launch = async (asDraft = false) => {
    if (!asDraft && d.schedule_type === "later" && new Date(d.scheduled_at).getTime() <= Date.now()) {
      toast.error(t("Pick a send time in the future."))
      return go(3)
    }
    setLaunching(true)
    try {
      const body = toBody(d)
      const created = await campaignsApi.create(asDraft ? { ...body, schedule_type: "later", scheduled_at: null } : body)
      if (!asDraft) {
        try {
          if (d.schedule_type === "now") await campaignsApi.sendNow(created.id)
          else await campaignsApi.schedule(created.id, { scheduled_at: body.scheduled_at!, timezone: body.timezone })
        } catch (e) {
          // The campaign exists as a draft: open it so the user can fix the cause and send from there.
          toast.error(`${d.schedule_type === "now" ? t("Saved as a draft but not sent:") : t("Saved as a draft but not scheduled:")} ${t(errorMessage(e))}`)
          router.push(`/campaigns/details?id=${created.id}`)
          return
        }
      }
      toast.success(t(asDraft ? "Draft saved" : d.schedule_type === "now" ? "Campaign launched" : "Campaign scheduled"))
      router.push(`/campaigns/details?id=${created.id}`)
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setLaunching(false)
    }
  }

  const checkCompliance = async () => {
    const text = d.template?.components.find((c) => c.type === "BODY")?.text
    if (!text) return
    setChecking(true)
    try {
      const r = await aiApi.complianceCheck({ body: text, category: d.template?.category })
      if (r.available === false) toast.info(t(AI_NOT_CONFIGURED))
      else setCompliance(r)
    } catch (e) {
      toast.error(t(isAiUnavailable(e) ? AI_NOT_CONFIGURED : errorMessage(e)))
    } finally {
      setChecking(false)
    }
  }

  const attach = async (file?: File) => {
    if (!file) return
    setUploading(true)
    try {
      const up = await uploadsApi.upload(file, "campaigns")
      if (up.id) set({ media: { id: up.id, url: up.url, name: up.file_name ?? file.name } })
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setUploading(false)
    }
  }

  const tplItems = (templates.data?.items ?? []).filter((x) => x.name.toLowerCase().includes(tplSearch.toLowerCase()))
  const varChoices = [
    { value: "{{contact.name}}", label: "Contact name" },
    { value: "{{contact.phone}}", label: "Contact phone" },
    { value: "{{contact.first_name}}", label: "Contact first name" },
    { value: "{{contact.email}}", label: "Contact email" },
    ...(Array.isArray(attrs.data) ? attrs.data : []).map((a) => ({ value: `{{contact.attributes.${a}}}`, label: t("Attribute: {name}", { name: a }) })),
  ]

  return (
    <>
      <PageHeader back="/campaigns" title="New campaign" description="Five short steps from template to inbox." />

      <nav aria-label={t("Campaign steps")} className="mb-6">
        <ol className="relative flex items-center justify-between gap-2 overflow-x-auto">
          {STEPS.map((s, i) => {
            const done = i < step
            const reachable = i <= step || valid.slice(0, i).every(Boolean)
            return (
              <li key={s.key} className="flex flex-1 items-center gap-2 last:flex-none">
                <button
                  disabled={!reachable}
                  onClick={() => go(i)}
                  className={cn("flex items-center gap-2 rounded-full py-1 pr-3 text-sm transition-colors disabled:opacity-50", i === step ? "font-semibold text-fg" : "text-muted")}
                >
                  <motion.span
                    animate={{ scale: i === step ? 1.08 : 1 }}
                    className={cn(
                      "flex size-8 shrink-0 items-center justify-center rounded-full text-xs font-semibold",
                      done ? "bg-primary text-primary-fg" : i === step ? "bg-lagoon text-white" : "bg-surface-2 text-muted",
                    )}
                  >
                    {done ? <Check className="size-4" /> : i + 1}
                  </motion.span>
                  <span className="hidden sm:inline">{t(s.label)}</span>
                </button>
                {i < STEPS.length - 1 && (
                  <span className="relative h-0.5 min-w-4 flex-1 overflow-hidden rounded-full bg-border">
                    <motion.span className="absolute inset-y-0 left-0 bg-primary" animate={{ width: done ? "100%" : "0%" }} transition={{ duration: 0.4 }} />
                  </span>
                )}
              </li>
            )
          })}
        </ol>
      </nav>

      <div className="grid grid-cols-1 gap-6 lg:grid-cols-[1fr_340px]">
        <Card className="overflow-hidden">
          <AnimatePresence mode="wait" custom={dir} initial={false}>
            <motion.div
              key={step}
              custom={dir}
              initial={{ opacity: 0, x: 24 * dir }}
              animate={{ opacity: 1, x: 0 }}
              exit={{ opacity: 0, x: -24 * dir }}
              transition={{ duration: 0.24, ease: [0.2, 0.7, 0.2, 1] }}
            >
              <CardBody className="space-y-5 p-6">
                {step === 0 && (
                  <>
                    <h2 className="text-xl font-semibold"><T>Name your campaign</T></h2>
                    <Field label="Campaign name" hint="Only your team sees this." required>
                      <Input autoFocus value={d.name} onChange={(e) => set({ name: e.target.value })} placeholder="Diwali sale, early access" />
                    </Field>
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                      <OptionCard active={d.campaign_type === "single_send"} onClick={() => set({ campaign_type: "single_send" })} icon={<Zap />} title="One-time broadcast" body="One message, sent once to the whole audience." />
                      <OptionCard active={d.campaign_type === "drip"} onClick={() => set({ campaign_type: "drip" })} icon={<Clock />} title="Drip" body="Enrol the audience into a timed series of messages." />
                    </div>
                    {d.campaign_type === "drip" && (
                      <Field label="Drip series" required>
                        <Select value={d.drip_id} onChange={(e) => set({ drip_id: e.target.value })}>
                          <option value="">Choose a drip</option>
                          {drips.data?.map((x) => (
                            <option key={x.id} value={x.id}>
                              {x.name}
                            </option>
                          ))}
                        </Select>
                      </Field>
                    )}
                    {options.length > 1 && (
                      <>
                        <div>
                          <h3 className="font-medium"><T>Send on</T></h3>
                          <p className="text-[13px] text-muted">
                            {t(d.campaign_type === "drip"
                              ? "The channel tried first. WhatsApp sends each step's template; other channels send the template's text."
                              : "The channel tried first. Other channels send the message you write, without templates.")}
                          </p>
                        </div>
                        <ChannelPicker options={options} value={d.channel} written={isWritten(d)} onChange={(channel) => set({ channel, fallbacks: d.fallbacks.filter((k) => k !== channel) })} />
                        <div>
                          <h3 className="font-medium"><T>If someone can&apos;t be reached</T></h3>
                          <p className="text-[13px] text-muted">
                            {t("Try these channels next, in order: when the person isn't on the channel, their 24 hours are over, or the channel refuses the message. Each person gets the message once.")}
                          </p>
                        </div>
                        <FallbackList options={options} primary={d.channel} value={d.fallbacks} onChange={(fallbacks) => set({ fallbacks })} />
                        {d.campaign_type === "single_send" && onWhatsApp(d) && fallbacksOf(d).length > 0 && (
                          <Field label="Move on from WhatsApp" hint="WhatsApp reports when a message arrives. The other channels never wait.">
                            <Select value={d.fallback_after_minutes ?? ""} onChange={(e) => set({ fallback_after_minutes: e.target.value ? Number(e.target.value) : null })}>
                              <option value="">Only when WhatsApp can&apos;t deliver it</option>
                              <option value="15">Also when not delivered within 15 minutes</option>
                              <option value="60">Also when not delivered within 1 hour</option>
                              <option value="240">Also when not delivered within 4 hours</option>
                              <option value="1440">Also when not delivered within 24 hours</option>
                            </Select>
                          </Field>
                        )}
                      </>
                    )}
                  </>
                )}

                {step === 1 && (
                  <>
                    <h2 className="text-xl font-semibold"><T>Who should get it?</T></h2>
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                      <OptionCard active={d.audience_type === "segment"} onClick={() => set({ audience_type: "segment" })} icon={<Filter />} title="A segment" body="A saved audience that updates itself." />
                      <OptionCard active={d.audience_type === "tags"} onClick={() => set({ audience_type: "tags" })} icon={<Tags />} title="Contacts with tags" body="Anyone carrying one of the tags you pick." />
                      <OptionCard active={d.audience_type === "contact_list"} onClick={() => set({ audience_type: "contact_list" })} icon={<Users />} title="Hand-picked contacts" body="Choose people one by one." />
                      <OptionCard active={d.audience_type === "all_contacts"} onClick={() => set({ audience_type: "all_contacts" })} icon={<UsersRound />} title="Everyone" body="All contacts who allow campaigns." />
                    </div>
                    <AudienceFields value={d} onChange={set} />
                  </>
                )}

                {step === 2 && (
                  <>
                    <h2 className="text-xl font-semibold"><T>Choose the message</T></h2>
                    {email && (
                      <div className="space-y-4 rounded-xl border border-border p-4">
                        <Field
                          label="Email subject"
                          hint={d.campaign_type === "single_send" && d.email_template_id ? "Leave empty to use the email template's subject." : "Contact fields like {{contact.first_name}} work here."}
                          required={!(d.campaign_type === "single_send" && d.email_template_id)}
                        >
                          <Input value={d.email_subject} maxLength={255} onChange={(e) => set({ email_subject: e.target.value })} placeholder="Our spring sale starts today" />
                        </Field>
                        {d.campaign_type === "single_send" && (
                          <Field label="Email template" hint="Optional. Sends this designed email instead of the plain text on email channels.">
                            <Select value={d.email_template_id} onChange={(e) => set({ email_template_id: e.target.value })}>
                              <option value="">Plain email with the message text</option>
                              {(emailTemplates.data?.items ?? []).map((x) => (
                                <option key={x.id} value={x.id}>
                                  {x.name}
                                </option>
                              ))}
                            </Select>
                          </Field>
                        )}
                        <p className="text-[13px] text-muted"><T>Every campaign email ends with an unsubscribe link.</T></p>
                      </div>
                    )}
                    {d.campaign_type === "drip" ? (
                      <p className="text-sm text-muted"><T>A drip sends the templates set on each of its steps, so there is nothing to pick here. Continue to schedule it.</T></p>
                    ) : (
                    <>
                    {!onWhatsApp(d) && (
                      <p className="text-sm text-muted">
                        {t("{channel} has no templates: write the message.", { channel: primary?.name ?? t("This channel") })} {primary?.window === "always" ? t("It reaches people who wrote in the last 24 hours.") : ""}
                      </p>
                    )}
                    {onWhatsApp(d) && (
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                      <OptionCard active={!written} onClick={() => set({ reach_method: "template" })} icon={<FileCheck2 />} title="Approved template" body="Reaches everyone in the audience, at any time." />
                      <OptionCard active={written} onClick={() => set({ reach_method: "session_message" })} icon={<PenLine />} title="Write a message" body="Only reaches people who wrote to you in the last 24 hours." />
                    </div>
                    )}
                    {written && <MessageComposer value={d.message_body} onChange={(message_body) => set({ message_body })} fields={varChoices} />}
                    {written && (
                      <div className="flex flex-wrap items-center gap-3">
                        {d.media ? (
                          <span className="flex items-center gap-2 rounded-lg border border-border px-3 py-1.5 text-sm">
                            <ImagePlus className="size-4 text-muted" />
                            <span className="max-w-[220px] truncate">{d.media.name}</span>
                            <Button variant="ghost" size="icon-sm" aria-label="Remove attachment" onClick={() => set({ media: null })}>
                              <X />
                            </Button>
                          </span>
                        ) : (
                          <label className={cn(buttonClass("outline", "sm"), "cursor-pointer", uploading && "pointer-events-none opacity-50")}>
                            <ImagePlus /> {uploading ? t("Uploading…") : t("Attach a picture or file")}
                            <input type="file" className="sr-only" accept="image/*,video/*,application/pdf" onChange={(e) => attach(e.target.files?.[0])} />
                          </label>
                        )}
                        <span className="text-[13px] text-muted"><T>Optional. Sent with the text where the channel allows it.</T></span>
                      </div>
                    )}
                    {!written && (
                    <>
                    {connected === false && <ConnectWhatsAppNotice>Campaigns need a connected number and an approved template.</ConnectWhatsAppNotice>}
                    <Input icon={<Search />} placeholder="Search approved templates" value={tplSearch} onChange={(e) => setTplSearch(e.target.value)} />
                    <div className="scrollbar-thin grid grid-cols-1 max-h-64 gap-2 overflow-y-auto sm:grid-cols-2">
                      {templates.isLoading && <SkeletonRows rows={3} />}
                      {!templates.isLoading && tplItems.length === 0 && (
                        <EmptyState
                          compact
                          className="sm:col-span-2"
                          title={tplSearch ? "No approved template matches" : "No approved templates yet"}
                          description={
                            tplSearch
                              ? "Try another name."
                              : "Campaigns can only send templates Meta has approved. Create one (or submit a draft) and come back once its status is Approved; review usually takes minutes."
                          }
                          action={
                            tplSearch ? undefined : (
                              <span className="flex flex-wrap justify-center gap-2">
                                <Link href="/campaigns/templates/new" className={buttonClass("primary", "sm")}>
                                  <T>Create a template</T>
                                </Link>
                                <Link href="/campaigns/templates/your" className={buttonClass("outline", "sm")}>
                                  <T>Your templates</T>
                                </Link>
                              </span>
                            )
                          }
                        />
                      )}
                      {tplItems.map((t) => (
                        <button
                          key={t.id}
                          onClick={() => set({ template: t, values: emptyValues(t.components) })}
                          className={cn(
                            "rounded-xl border p-3 text-left transition-colors",
                            d.template?.id === t.id ? "border-primary bg-primary-soft/50" : "border-border hover:border-primary/40",
                          )}
                        >
                          <span className="flex items-center justify-between gap-2">
                            <span className="truncate text-sm font-medium">{t.name}</span>
                            <Badge tone="accent">{t.category.toLowerCase()}</Badge>
                          </span>
                          <span className="mt-1 line-clamp-2 text-xs text-muted">{t.components.find((c) => c.type === "BODY")?.text}</span>
                        </button>
                      ))}
                    </div>
                    {d.template && <TemplateValueFields components={d.template.components} value={d.values} onChange={(values) => set({ values })} fields={varChoices} />}
                    {d.template && needsOtherText(d) && (
                      <Field label="Text for the other channels" hint="Leave empty to send the template's text. Contact fields and {Hi|Hello} wordings work here too." error={contactTextProblem(d.other_text) ?? undefined}>
                        <Textarea value={d.other_text} maxLength={4096} className="min-h-[110px]" onChange={(e) => set({ other_text: e.target.value })} />
                      </Field>
                    )}
                    {d.template && ai.configured && (
                      <div className="space-y-2">
                        <div className="flex flex-wrap items-center gap-3">
                          <Button variant="outline" size="sm" loading={checking} onClick={checkCompliance}>
                            <ShieldCheck /> Check against WhatsApp policy
                          </Button>
                          {compliance && (
                            <span className={cn("text-sm", compliance.compliant ? "text-success" : "text-warning")}>
                              {compliance.compliant ? t("Looks compliant.") : t("Review these before sending:")}
                            </span>
                          )}
                        </div>
                        {compliance && !compliance.compliant && compliance.issues.length > 0 && (
                          <ul className="space-y-1 text-sm">
                            {compliance.issues.map((issue, i) => (
                              <li key={i} className={cn("flex gap-2", issue.severity === "high" ? "text-danger" : "text-warning")}>
                                <span className="font-medium capitalize">{issue.severity}:</span>
                                <span className="text-fg">{issue.message}</span>
                              </li>
                            ))}
                          </ul>
                        )}
                      </div>
                    )}
                    </>
                    )}
                    </>
                    )}
                  </>
                )}

                {step === 3 && (
                  <>
                    <h2 className="text-xl font-semibold"><T>When should it go out?</T></h2>
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                      <OptionCard active={d.schedule_type === "now"} onClick={() => set({ schedule_type: "now" })} icon={<Rocket />} title="Send right away" body="Messages start leaving as soon as you launch." />
                      <OptionCard active={d.schedule_type === "later"} onClick={() => set({ schedule_type: "later" })} icon={<Clock />} title="Schedule for later" body="Pick a date and time in your time zone." />
                    </div>
                    {d.schedule_type === "later" && (
                      <Field label="Send at" hint={t("Time zone: {zone}", { zone: browserTimezone() })}>
                        <Input type="datetime-local" value={d.scheduled_at} onChange={(e) => set({ scheduled_at: e.target.value })} />
                      </Field>
                    )}
                    {d.schedule_type === "later" && written && (
                      <p className="rounded-lg bg-warning-soft p-3 text-sm text-warning">
                        <T>This message only reaches people who wrote to you in the 24 hours before it goes out. For a later send, an approved template reaches everyone.</T>
                      </p>
                    )}
                    <label className="flex items-start gap-3 rounded-xl border border-border p-4">
                      <Switch checked={d.auto_retry_enabled} onCheckedChange={(v) => set({ auto_retry_enabled: v })} label={t("Retry failed messages")} />
                      <span>
                        <span className="block text-sm font-medium"><T>Retry failed messages automatically</T></span>
                        <span className="text-[13px] text-muted"><T>Temporary failures (like WhatsApp being busy or unreachable) are retried up to 4 times within 24 hours.</T></span>
                      </span>
                    </label>
                  </>
                )}

                {step === 4 && (
                  <>
                    <h2 className="text-xl font-semibold"><T>Ready to launch</T></h2>
                    <dl className="divide-y divide-border rounded-xl border border-border text-sm">
                      {[
                        ["Name", d.name],
                        ["Type", t(d.campaign_type === "drip" ? "Drip series" : "One-time broadcast")],
                        [
                          "Audience",
                          d.audience_type === "segment"
                            ? segments.data?.items.find((s) => s.id === d.segment_id)?.name
                            : d.audience_type === "tags"
                              ? t("Tagged {tags}", { tags: (tags.data ?? []).filter((x) => d.tag_ids.includes(x.id)).map((x) => x.name).join(", ") })
                              : d.audience_type === "contact_list"
                                ? t("{count} hand-picked contacts", { count: d.contact_ids.length })
                                : t("Everyone who allows campaigns"),
                        ],
                        d.campaign_type === "drip"
                          ? ["Drip series", drips.data?.find((x) => x.id === d.drip_id)?.name ?? "—"]
                          : written
                            ? ["Message", wordings(d.message_body) > 1 ? t("Written for this campaign, {count} versions", { count: formatNumber(wordings(d.message_body)) }) : t("Written for this campaign")]
                            : ["Template", `${d.template?.name} (${d.template?.language})`],
                        [
                          "Channels",
                          [primary?.name ?? "WhatsApp", ...fallbacksOf(d).map((k) => options.find((o) => o.key === k)?.name ?? t("Removed channel"))].join(t(", then ")),
                        ],
                        ...(email ? [["Email subject", d.email_subject.trim() || t("From the email template")]] : []),
                        ["Sends", d.schedule_type === "now" ? t("Immediately") : new Date(d.scheduled_at).toLocaleString()],
                        ["Auto retry", t(d.auto_retry_enabled ? "On" : "Off")],
                      ].map(([k, v]) => (
                        <div key={k} className="grid grid-cols-[120px_1fr] gap-3 px-4 py-3">
                          <dt className="text-muted">{t(k as string)}</dt>
                          <dd className="font-medium">{v}</dd>
                        </div>
                      ))}
                    </dl>
                    <p className="flex items-start gap-2 text-[13px] text-muted">
                      <Sparkles className="mt-0.5 size-4 shrink-0 text-accent" />
                      <T>Meta charges per delivered marketing conversation. Check your daily limit on the campaigns page before large sends.</T>
                    </p>
                  </>
                )}
              </CardBody>
            </motion.div>
          </AnimatePresence>
          <div className="flex items-center justify-between border-t border-border bg-surface-2/40 px-6 py-3">
            <Button variant="ghost" disabled={step === 0} onClick={() => go(step - 1)}>
              <ChevronLeft /> Back
            </Button>
            {step < STEPS.length - 1 ? (
              <Button disabled={!valid[step]} onClick={() => go(step + 1)}>
                Continue <ChevronRight />
              </Button>
            ) : (
              <div className="flex gap-2">
                <Button variant="outline" loading={launching} onClick={() => launch(true)}>
                  Save draft
                </Button>
                <Button loading={launching} disabled={!valid.every(Boolean)} onClick={() => launch(false)}>
                  <Rocket /> {d.schedule_type === "now" ? "Launch campaign" : "Schedule campaign"}
                </Button>
              </div>
            )}
          </div>
        </Card>

        <aside className="space-y-4 lg:sticky lg:top-24 lg:self-start">
          {step <= 1 ? (
            <AudienceCount draft={d} />
          ) : (
            <>
              <WhatsAppPreview
                components={written ? (d.message_body.trim() ? [{ type: "BODY", text: exampleText(d.message_body, example) }] : []) : (d.template?.components ?? [])}
                variables={written ? {} : d.values.vars}
                mediaUrl={written ? null : d.values.media}
                cards={d.values.cards}
                empty={t(written ? "Write a message to preview it." : "Pick a template to preview it.")}
              />
              {written && wordings(d.message_body) > 1 && (
                <p className="text-center">
                  <Button variant="ghost" size="sm" onClick={() => setExample((n) => n + 1)}>
                    <Shuffle /> Another example
                  </Button>
                </p>
              )}
            </>
          )}
          {step > 1 && <AudienceCount draft={d} />}
        </aside>
      </div>
    </>
  )
}
