"use client"

import { useEffect, useMemo, useState } from "react"
import { useRouter } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { AnimatePresence, motion } from "framer-motion"
import { Check, ChevronLeft, ChevronRight, Clock, Filter, Rocket, Search, ShieldCheck, Sparkles, Tags, Upload, Users, UsersRound, Zap } from "lucide-react"
import { toast } from "sonner"
import { campaignsApi, type CampaignBody } from "@/api/campaigns.api"
import { contactsApi, segmentsApi, tagsApi, attributeKeysApi } from "@/api/contacts.api"
import { messageTemplatesApi } from "@/api/templates.api"
import { dripsApi, aiApi } from "@/api/automations.api"
import { uploadsApi } from "@/api/inbox.api"
import { Button } from "@/components/ui/button"
import { Card, CardBody } from "@/components/ui/card"
import { Field, Input, Select } from "@/components/ui/input"
import { Switch, Checkbox } from "@/components/ui/switch"
import { Badge } from "@/components/ui/badge"
import { SkeletonRows } from "@/components/ui/skeleton"
import { ChipInput } from "@/components/shared/chip-input"
import { PageHeader } from "@/components/shared/page-header"
import { EmptyState } from "@/components/shared/states"
import { AnimatedCounter } from "@/components/shared/animated-counter"
import { WhatsAppPreview, templateVariables } from "@/components/templates/whatsapp-preview"
import { useDebounce } from "@/hooks/use-debounce"
import { errorMessage } from "@/lib/http"
import { contactPhone } from "@/lib/phone"
import { cn, formatNumber } from "@/lib/utils"
import type { MessageTemplate } from "@/types/models"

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
  campaign_type: "one_time" | "drip"
  drip_id: string
  audience_type: Audience
  segment_id: string
  tags: string[]
  contact_ids: string[]
  template: MessageTemplate | null
  variables: Record<string, string>
  header_media_url: string
  schedule_type: "now" | "later"
  scheduled_at: string
  auto_retry_enabled: boolean
}

const initial: Draft = {
  name: "",
  campaign_type: "one_time",
  drip_id: "",
  audience_type: "segment",
  segment_id: "",
  tags: [],
  contact_ids: [],
  template: null,
  variables: {},
  header_media_url: "",
  schedule_type: "now",
  scheduled_at: "",
  auto_retry_enabled: true,
}

function toBody(d: Draft): CampaignBody {
  return {
    name: d.name.trim(),
    channel: "whatsapp",
    campaign_type: d.campaign_type,
    drip_id: d.campaign_type === "drip" ? d.drip_id || null : null,
    audience_type: d.audience_type,
    segment_id: d.audience_type === "segment" ? d.segment_id || null : null,
    tags: d.audience_type === "tags" ? d.tags : undefined,
    contact_ids: d.audience_type === "contacts" ? d.contact_ids : undefined,
    message_template_id: d.template?.id ?? "",
    template_language: d.template?.language,
    template_variables: d.variables,
    header_media_url: d.header_media_url || null,
    schedule_type: d.schedule_type,
    scheduled_at: d.schedule_type === "later" && d.scheduled_at ? new Date(d.scheduled_at).toISOString() : null,
    timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
    auto_retry_enabled: d.auto_retry_enabled,
  }
}

function OptionCard({ active, onClick, icon, title, body }: { active: boolean; onClick: () => void; icon: React.ReactNode; title: string; body: string }) {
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
      <span className="font-medium">{title}</span>
      <span className="text-[13px] text-muted">{body}</span>
      {active && (
        <motion.span layoutId="opt-check" className="absolute right-3 top-3 flex size-5 items-center justify-center rounded-full bg-primary text-primary-fg">
          <Check className="size-3" />
        </motion.span>
      )}
    </motion.button>
  )
}

function AudienceCount({ draft }: { draft: Draft }) {
  const body = useDebounce(
    JSON.stringify({ audience_type: draft.audience_type, segment_id: draft.segment_id, tags: draft.tags, contact_ids: draft.contact_ids }),
    400,
  )
  const ready =
    draft.audience_type === "all" ||
    (draft.audience_type === "segment" && !!draft.segment_id) ||
    (draft.audience_type === "tags" && draft.tags.length > 0) ||
    (draft.audience_type === "contacts" && draft.contact_ids.length > 0)
  const q = useQuery({ queryKey: ["audience-count", body], queryFn: () => campaignsApi.audienceCounts(JSON.parse(body)), enabled: ready })
  return (
    <div className="lagoon-pattern rounded-xl p-5 text-white">
      <p className="text-sm text-lagoon-fg/80">Will receive this campaign</p>
      <p className="mt-1 font-display text-4xl font-semibold tabular-nums">
        {!ready ? "—" : q.isLoading ? "…" : <AnimatedCounter key={q.data?.valid} value={q.data?.valid ?? 0} />}
      </p>
      {q.data && (
        <div className="mt-3 space-y-1 text-[13px] text-lagoon-fg/80">
          <p>{formatNumber(q.data.total)} in this audience</p>
          {!!q.data.invalid && <p>{formatNumber(q.data.invalid)} have an invalid number and will be skipped</p>}
          {!!q.data.opted_out && <p>{formatNumber(q.data.opted_out)} opted out of campaigns</p>}
        </div>
      )}
      {q.error ? <p className="mt-2 text-xs text-lagoon-fg/80">{errorMessage(q.error)}</p> : null}
    </div>
  )
}

function ContactPicker({ value, onChange }: { value: string[]; onChange: (v: string[]) => void }) {
  const [search, setSearch] = useState("")
  const s = useDebounce(search, 300)
  const q = useQuery({ queryKey: ["contacts", "picker", s], queryFn: () => contactsApi.list({ search: s || undefined, per_page: 30, allow_campaign: true }) })
  return (
    <div className="rounded-xl border border-border">
      <div className="border-b border-border p-2">
        <Input icon={<Search />} value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Search contacts" className="h-9" />
      </div>
      <ul className="scrollbar-thin max-h-64 overflow-y-auto p-1">
        {q.isLoading && <SkeletonRows rows={3} className="p-2" />}
        {q.data?.items.map((c) => {
          const on = value.includes(c.id)
          return (
            <li key={c.id}>
              <label className="flex cursor-pointer items-center gap-3 rounded-lg px-2 py-1.5 hover:bg-surface-2">
                <Checkbox checked={on} onCheckedChange={(v) => onChange(v ? [...value, c.id] : value.filter((x) => x !== c.id))} label={c.name} />
                <span className="flex-1 truncate text-sm">{c.name}</span>
                <span className="text-xs text-muted tabular-nums">{contactPhone(c)}</span>
              </label>
            </li>
          )
        })}
      </ul>
      <p className="border-t border-border px-3 py-2 text-xs text-muted">{value.length} selected</p>
    </div>
  )
}

export function CampaignWizard() {
  const router = useRouter()
  const [step, setStep] = useState(0)
  const [dir, setDir] = useState(1)
  const [d, setD] = useState<Draft>(initial)
  const [launching, setLaunching] = useState(false)
  const [checking, setChecking] = useState(false)
  const [compliance, setCompliance] = useState<{ compliant: boolean; issues?: string[]; suggestion?: string } | null>(null)
  const set = (p: Partial<Draft>) => setD((x) => ({ ...x, ...p }))

  const segments = useQuery({ queryKey: ["segments", "all"], queryFn: () => segmentsApi.list({ per_page: 100 }) })
  const tags = useQuery({ queryKey: ["tags", "names"], queryFn: tagsApi.names })
  const drips = useQuery({ queryKey: ["drips", "names"], queryFn: dripsApi.names, enabled: d.campaign_type === "drip" })
  const templates = useQuery({ queryKey: ["templates", "approved"], queryFn: () => messageTemplatesApi.list({ status: "APPROVED", per_page: 100 }) })
  const attrs = useQuery({ queryKey: ["attribute-keys", "names"], queryFn: attributeKeysApi.names })
  const [tplSearch, setTplSearch] = useState("")

  const varKeys = useMemo(() => (d.template ? templateVariables(d.template.components) : []), [d.template])
  const header = d.template?.components.find((c) => c.type === "HEADER")
  const needsMedia = !!header?.format && header.format !== "TEXT" && header.format !== "LOCATION"

  useEffect(() => {
    // A new template invalidates the previous compliance verdict.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setCompliance(null)
  }, [d.template])

  const valid = [
    d.name.trim().length > 1 && (d.campaign_type === "one_time" || !!d.drip_id),
    d.audience_type === "all" ||
      (d.audience_type === "segment" && !!d.segment_id) ||
      (d.audience_type === "tags" && d.tags.length > 0) ||
      (d.audience_type === "contacts" && d.contact_ids.length > 0),
    !!d.template && varKeys.every((k) => d.variables[k]?.trim()) && (!needsMedia || !!d.header_media_url),
    d.schedule_type === "now" || !!d.scheduled_at,
    true,
  ]

  const go = (to: number) => {
    setDir(to > step ? 1 : -1)
    setStep(to)
  }

  const launch = async (asDraft = false) => {
    if (!asDraft && d.schedule_type === "later" && new Date(d.scheduled_at).getTime() <= Date.now()) {
      toast.error("Pick a send time in the future.")
      return go(3)
    }
    setLaunching(true)
    try {
      const body = toBody(d)
      const created = await campaignsApi.create(asDraft ? { ...body, schedule_type: "later", scheduled_at: null } : body)
      if (!asDraft) {
        if (d.schedule_type === "now") await campaignsApi.sendNow(created.id)
        else await campaignsApi.schedule(created.id, { scheduled_at: body.scheduled_at!, timezone: body.timezone })
      }
      toast.success(asDraft ? "Draft saved" : d.schedule_type === "now" ? "Campaign launched" : "Campaign scheduled")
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
      setCompliance(await aiApi.complianceCheck({ text, category: d.template?.category }))
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setChecking(false)
    }
  }

  const tplItems = (templates.data?.items ?? []).filter((t) => t.name.toLowerCase().includes(tplSearch.toLowerCase()))
  const varChoices = [
    { value: "{{contact.name}}", label: "Contact name" },
    { value: "{{contact.phone}}", label: "Contact phone" },
    ...(Array.isArray(attrs.data) ? attrs.data : []).map((a) => ({ value: `{{attribute.${a}}}`, label: `Attribute: ${a}` })),
  ]

  return (
    <>
      <PageHeader back="/campaigns" title="New campaign" description="Five short steps from template to inbox." />

      <nav aria-label="Campaign steps" className="mb-6">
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
                  <span className="hidden sm:inline">{s.label}</span>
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

      <div className="grid gap-6 lg:grid-cols-[1fr_340px]">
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
                    <h2 className="text-xl font-semibold">Name your campaign</h2>
                    <Field label="Campaign name" hint="Only your team sees this." required>
                      <Input autoFocus value={d.name} onChange={(e) => set({ name: e.target.value })} placeholder="Diwali sale, early access" />
                    </Field>
                    <div className="grid gap-3 sm:grid-cols-2">
                      <OptionCard active={d.campaign_type === "one_time"} onClick={() => set({ campaign_type: "one_time" })} icon={<Zap />} title="One-time broadcast" body="One template, sent once to the whole audience." />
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
                  </>
                )}

                {step === 1 && (
                  <>
                    <h2 className="text-xl font-semibold">Who should get it?</h2>
                    <div className="grid gap-3 sm:grid-cols-2">
                      <OptionCard active={d.audience_type === "segment"} onClick={() => set({ audience_type: "segment" })} icon={<Filter />} title="A segment" body="A saved audience that updates itself." />
                      <OptionCard active={d.audience_type === "tags"} onClick={() => set({ audience_type: "tags" })} icon={<Tags />} title="Contacts with tags" body="Anyone carrying one of the tags you pick." />
                      <OptionCard active={d.audience_type === "contacts"} onClick={() => set({ audience_type: "contacts" })} icon={<Users />} title="Hand-picked contacts" body="Choose people one by one." />
                      <OptionCard active={d.audience_type === "all"} onClick={() => set({ audience_type: "all" })} icon={<UsersRound />} title="Everyone" body="All contacts who allow campaigns." />
                    </div>
                    {d.audience_type === "segment" && (
                      <Field label="Segment">
                        <Select value={d.segment_id} onChange={(e) => set({ segment_id: e.target.value })}>
                          <option value="">Choose a segment</option>
                          {segments.data?.items.map((s) => (
                            <option key={s.id} value={s.id}>
                              {s.name} ({formatNumber(s.contacts_count)})
                            </option>
                          ))}
                        </Select>
                      </Field>
                    )}
                    {d.audience_type === "tags" && (
                      <Field label="Tags">
                        <ChipInput value={d.tags} onChange={(tags) => set({ tags })} suggestions={Array.isArray(tags.data) ? tags.data : []} placeholder="Type a tag" />
                      </Field>
                    )}
                    {d.audience_type === "contacts" && <ContactPicker value={d.contact_ids} onChange={(contact_ids) => set({ contact_ids })} />}
                  </>
                )}

                {step === 2 && (
                  <>
                    <h2 className="text-xl font-semibold">Choose the message</h2>
                    <p className="-mt-3 text-sm text-muted">Campaigns can only use templates Meta has approved.</p>
                    <Input icon={<Search />} placeholder="Search approved templates" value={tplSearch} onChange={(e) => setTplSearch(e.target.value)} />
                    <div className="scrollbar-thin grid max-h-64 gap-2 overflow-y-auto sm:grid-cols-2">
                      {templates.isLoading && <SkeletonRows rows={3} />}
                      {!templates.isLoading && tplItems.length === 0 && (
                        <EmptyState compact title="No approved templates" description="Create one in the template library and wait for approval." />
                      )}
                      {tplItems.map((t) => (
                        <button
                          key={t.id}
                          onClick={() => set({ template: t, variables: {}, header_media_url: "" })}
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
                    {varKeys.length > 0 && (
                      <div className="space-y-3 rounded-xl bg-surface-2/50 p-4">
                        <p className="text-sm font-medium">Fill the variables</p>
                        {varKeys.map((k) => (
                          <div key={k} className="grid items-center gap-2 sm:grid-cols-[90px_1fr_180px]">
                            <span className="font-mono text-xs text-muted">{`{{${k}}}`}</span>
                            <Input value={d.variables[k] ?? ""} onChange={(e) => set({ variables: { ...d.variables, [k]: e.target.value } })} placeholder="Text or a contact field" aria-label={`Value for ${k}`} />
                            <Select aria-label={`Contact field for ${k}`} value="" onChange={(e) => e.target.value && set({ variables: { ...d.variables, [k]: e.target.value } })}>
                              <option value="">Insert contact field</option>
                              {varChoices.map((v) => (
                                <option key={v.value} value={v.value}>
                                  {v.label}
                                </option>
                              ))}
                            </Select>
                          </div>
                        ))}
                      </div>
                    )}
                    {needsMedia && (
                      <Field label={`Header ${header?.format?.toLowerCase()}`} hint="Upload the file every recipient sees above the message." required>
                        <div className="flex gap-2">
                          <Input value={d.header_media_url} onChange={(e) => set({ header_media_url: e.target.value })} placeholder="https://" />
                          <label className="inline-flex h-10 cursor-pointer items-center gap-2 rounded-[10px] border border-border px-3 text-sm hover:bg-surface-2">
                            <Upload className="size-4" /> Upload
                            <input
                              type="file"
                              hidden
                              onChange={async (e) => {
                                const f = e.target.files?.[0]
                                if (!f) return
                                try {
                                  const up = await uploadsApi.upload(f, "campaigns")
                                  set({ header_media_url: up.url })
                                } catch (err) {
                                  toast.error(errorMessage(err))
                                }
                              }}
                            />
                          </label>
                        </div>
                      </Field>
                    )}
                    {d.template && (
                      <div className="flex flex-wrap items-center gap-3">
                        <Button variant="outline" size="sm" loading={checking} onClick={checkCompliance}>
                          <ShieldCheck /> Check against WhatsApp policy
                        </Button>
                        {compliance && (
                          <span className={cn("text-sm", compliance.compliant ? "text-success" : "text-warning")}>
                            {compliance.compliant ? "Looks compliant." : compliance.issues?.join(" ") || compliance.suggestion}
                          </span>
                        )}
                      </div>
                    )}
                  </>
                )}

                {step === 3 && (
                  <>
                    <h2 className="text-xl font-semibold">When should it go out?</h2>
                    <div className="grid gap-3 sm:grid-cols-2">
                      <OptionCard active={d.schedule_type === "now"} onClick={() => set({ schedule_type: "now" })} icon={<Rocket />} title="Send right away" body="Messages start leaving as soon as you launch." />
                      <OptionCard active={d.schedule_type === "later"} onClick={() => set({ schedule_type: "later" })} icon={<Clock />} title="Schedule for later" body="Pick a date and time in your time zone." />
                    </div>
                    {d.schedule_type === "later" && (
                      <Field label="Send at" hint={`Time zone: ${Intl.DateTimeFormat().resolvedOptions().timeZone}`}>
                        <Input type="datetime-local" value={d.scheduled_at} onChange={(e) => set({ scheduled_at: e.target.value })} />
                      </Field>
                    )}
                    <label className="flex items-start gap-3 rounded-xl border border-border p-4">
                      <Switch checked={d.auto_retry_enabled} onCheckedChange={(v) => set({ auto_retry_enabled: v })} label="Retry failed messages" />
                      <span>
                        <span className="block text-sm font-medium">Retry failed messages automatically</span>
                        <span className="text-[13px] text-muted">Temporary failures (like a phone being offline) are retried for up to 24 hours.</span>
                      </span>
                    </label>
                  </>
                )}

                {step === 4 && (
                  <>
                    <h2 className="text-xl font-semibold">Ready to launch</h2>
                    <dl className="divide-y divide-border rounded-xl border border-border text-sm">
                      {[
                        ["Name", d.name],
                        ["Type", d.campaign_type === "drip" ? "Drip series" : "One-time broadcast"],
                        [
                          "Audience",
                          d.audience_type === "segment"
                            ? segments.data?.items.find((s) => s.id === d.segment_id)?.name
                            : d.audience_type === "tags"
                              ? `Tagged ${d.tags.join(", ")}`
                              : d.audience_type === "contacts"
                                ? `${d.contact_ids.length} hand-picked contacts`
                                : "Everyone who allows campaigns",
                        ],
                        ["Template", `${d.template?.name} (${d.template?.language})`],
                        ["Sends", d.schedule_type === "now" ? "Immediately" : new Date(d.scheduled_at).toLocaleString()],
                        ["Auto retry", d.auto_retry_enabled ? "On" : "Off"],
                      ].map(([k, v]) => (
                        <div key={k} className="grid grid-cols-[120px_1fr] gap-3 px-4 py-3">
                          <dt className="text-muted">{k}</dt>
                          <dd className="font-medium">{v}</dd>
                        </div>
                      ))}
                    </dl>
                    <p className="flex items-start gap-2 text-[13px] text-muted">
                      <Sparkles className="mt-0.5 size-4 shrink-0 text-accent" />
                      Meta charges per delivered marketing conversation. Check your daily limit on the campaigns page before large sends.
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
            <WhatsAppPreview components={d.template?.components ?? []} variables={d.variables} mediaUrl={d.header_media_url} empty="Pick a template to preview it." />
          )}
          {step > 1 && <AudienceCount draft={d} />}
        </aside>
      </div>
    </>
  )
}
