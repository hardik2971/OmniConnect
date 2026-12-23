"use client"

import { useRef, useState } from "react"
import { useRouter, useSearchParams } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { AnimatePresence, motion } from "framer-motion"
import { Bold, Braces, Italic, Link2, Phone, Plus, Reply, Sparkles, Strikethrough, Copy, Trash2, Wand2 } from "lucide-react"
import { toast } from "sonner"
import { messageTemplatesApi, templateCatalogApi } from "@/api/templates.api"
import { aiApi, type AiTone } from "@/api/automations.api"
import { AI_NOT_CONFIGURED, isAiUnavailable, useAiStatus } from "@/hooks/use-ai-status"
import { Button } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input, Select, Textarea } from "@/components/ui/input"
import { Tabs } from "@/components/ui/tabs"
import { Skeleton } from "@/components/ui/skeleton"
import { PageHeader } from "@/components/shared/page-header"
import { ErrorState } from "@/components/shared/states"
import { MediaField } from "@/components/shared/media-field"
import { CarouselEditor, blankCarousel, carouselComponent, carouselFrom, carouselProblem, type CarouselState } from "@/components/templates/carousel-editor"
import { ownMedia } from "@/components/templates/template-values"
import { WhatsAppPreview, templateVariables } from "@/components/templates/whatsapp-preview"
import { ConnectWhatsAppNotice, useWhatsAppConnected } from "@/components/templates/channel-notice"
import { ApiError, errorMessage } from "@/lib/http"
import { T, useT } from "@/lib/i18n"
import { cn } from "@/lib/utils"
import type { TemplateButton, TemplateComponent } from "@/types/models"

type HeaderFormat = "NONE" | "TEXT" | "IMAGE" | "VIDEO" | "DOCUMENT"

interface State {
  name: string
  category: "MARKETING" | "UTILITY" | "AUTHENTICATION"
  language: string
  headerFormat: HeaderFormat
  headerText: string
  /** Sample file of a media header. */
  headerMedia: string
  body: string
  footer: string
  buttons: TemplateButton[]
  samples: Record<string, string>
  /** Set = the message carries a row of cards in place of a header, footer and buttons. */
  carousel: CarouselState | null
}

const LANGUAGES = [
  ["en", "English"], ["en_US", "English (US)"], ["en_GB", "English (UK)"], ["hi", "Hindi"], ["es", "Spanish"], ["pt_BR", "Portuguese (BR)"],
  ["ar", "Arabic"], ["fr", "French"], ["de", "German"], ["id", "Indonesian"], ["it", "Italian"], ["ta", "Tamil"], ["te", "Telugu"], ["mr", "Marathi"], ["bn", "Bengali"],
]

/** Key of the header variable's sample; the body's own {{1}} is a different value. */
const HEADER_SAMPLE = "header"
const EDITABLE = ["HEADER", "BODY", "FOOTER", "BUTTONS", "CAROUSEL"]
const EDITABLE_BUTTONS = ["QUICK_REPLY", "URL", "PHONE_NUMBER", "COPY_CODE"]
/** WhatsApp's caps; quick replies only count towards the total of 10. */
const BUTTON_CAPS: Partial<Record<TemplateButton["type"], number>> = { URL: 2, PHONE_NUMBER: 1, COPY_CODE: 1 }

/** True when saving from this editor would drop part of the template (limited-time offer, flow button …). */
function hasMore(components: TemplateComponent[]): boolean {
  return components.some(
    (c) =>
      !EDITABLE.includes(c.type) ||
      c.format === "LOCATION" ||
      (c.buttons ?? []).some((b) => !EDITABLE_BUTTONS.includes(b.type)) ||
      (c.cards ?? []).some((card) => hasMore(card.components) || card.components.some((x) => x.format === "TEXT" || x.format === "DOCUMENT")),
  )
}

/** Sample values Meta saw at review time (`example.body_text[0]`), keyed by variable name. */
function samplesFrom(body?: TemplateComponent): Record<string, string> {
  const names = templateVariables(body ? [body] : [])
  const ex = (body?.example as { body_text?: unknown[][] } | undefined)?.body_text?.[0]
  const out: Record<string, string> = {}
  if (Array.isArray(ex)) names.forEach((n, i) => (ex[i] !== undefined && ex[i] !== null ? (out[n] = String(ex[i])) : null))
  return out
}

function headerSample(h?: TemplateComponent): Record<string, string> {
  const v = (h?.example as { header_text?: unknown[] } | undefined)?.header_text?.[0]
  return v === undefined || v === null ? {} : { [HEADER_SAMPLE]: String(v) }
}

function fromComponents(components: TemplateComponent[], base: Partial<State>): State {
  const h = components.find((c) => c.type === "HEADER")
  const body = components.find((c) => c.type === "BODY")
  return {
    name: base.name ?? "",
    category: (base.category as State["category"]) ?? "MARKETING",
    language: base.language ?? "en",
    headerFormat: (h?.format as HeaderFormat) ?? "NONE",
    headerText: h?.text ?? "",
    headerMedia: ownMedia(h),
    body: components.find((c) => c.type === "BODY")?.text ?? "",
    footer: components.find((c) => c.type === "FOOTER")?.text ?? "",
    buttons: components.find((c) => c.type === "BUTTONS")?.buttons ?? [],
    samples: { ...samplesFrom(body), ...headerSample(h) },
    carousel: ((c) => (c ? carouselFrom(c) : null))(components.find((c) => c.type === "CAROUSEL")),
  }
}

function toComponents(s: State): TemplateComponent[] {
  const out: TemplateComponent[] = []
  const vars = templateVariables([{ type: "BODY", text: s.body }])
  const text: TemplateComponent = { type: "BODY", text: s.body, example: vars.length ? { body_text: [vars.map((v) => s.samples[v] || v)] } : undefined }
  if (s.carousel) return [text, carouselComponent(s.carousel)]
  if (s.headerFormat === "TEXT") {
    const inHeader = templateVariables([{ type: "HEADER", format: "TEXT", text: s.headerText }])
    out.push({ type: "HEADER", format: "TEXT", text: s.headerText, example: inHeader.length ? { header_text: [s.samples[HEADER_SAMPLE] || inHeader[0]] } : undefined })
  } else if (s.headerFormat !== "NONE") out.push({ type: "HEADER", format: s.headerFormat, media_url: s.headerMedia || undefined })
  out.push(text)
  if (s.footer.trim()) out.push({ type: "FOOTER", text: s.footer })
  if (s.buttons.length) out.push({ type: "BUTTONS", buttons: s.buttons })
  return out
}

const LIMITS = { header: 60, body: 1024, footer: 60, button: 25 }

/** `submitted`: the template already has a Meta id (edits are re-reviewed); otherwise it is new or a DRAFT. */
function Editor({ initial, editingId, submitted }: { initial: State; editingId: string | null; submitted: boolean }) {
  const router = useRouter()
  const t = useT()
  const [s, setS] = useState<State>(initial)
  const [saving, setSaving] = useState<"draft" | "submit" | null>(null)
  const connected = useWhatsAppConnected()
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [aiOpen, setAiOpen] = useState(false)
  const [prompt, setPrompt] = useState("")
  const [aiBusy, setAiBusy] = useState(false)
  const [tone, setTone] = useState<AiTone>("friendly")
  const ai = useAiStatus()
  const body = useRef<HTMLTextAreaElement>(null)
  const set = (p: Partial<State>) => setS((x) => ({ ...x, ...p }))
  const vars = templateVariables([{ type: "BODY", text: s.body }])
  const headerVars = s.headerFormat === "TEXT" ? templateVariables([{ type: "HEADER", format: "TEXT", text: s.headerText }]) : []
  const components = toComponents(s)

  const wrap = (mark: string) => {
    const el = body.current
    if (!el) return
    const { selectionStart: a, selectionEnd: b } = el
    const sel = s.body.slice(a, b) || "text"
    const next = s.body.slice(0, a) + mark + sel + mark + s.body.slice(b)
    set({ body: next })
    requestAnimationFrame(() => {
      el.focus()
      el.setSelectionRange(a + mark.length, a + mark.length + sel.length)
    })
  }
  const addVar = () => {
    const n = vars.filter((v) => /^\d+$/.test(v)).length + 1
    const el = body.current
    const pos = el?.selectionStart ?? s.body.length
    set({ body: s.body.slice(0, pos) + `{{${n}}}` + s.body.slice(pos) })
  }

  const addButton = (type: TemplateButton["type"]) => {
    if (s.buttons.length >= 10) return toast.error(t("WhatsApp allows up to 10 buttons."))
    const cap = BUTTON_CAPS[type]
    if (cap && s.buttons.filter((b) => b.type === type).length >= cap) return toast.error(cap === 1 ? t("WhatsApp allows one button of this kind.") : t("WhatsApp allows {count} buttons of this kind.", { count: cap }))
    const b: TemplateButton =
      type === "URL" ? { type, text: "Visit website", url: "https://" } : type === "PHONE_NUMBER" ? { type, text: "Call us", phone_number: "+" } : type === "COPY_CODE" ? { type, example: "SAVE20" } : { type: "QUICK_REPLY", text: "" }
    set({ buttons: [...s.buttons, b] })
  }
  const setButton = (i: number, patch: Partial<TemplateButton>) =>
    set({ buttons: s.buttons.map((b, j) => (j === i ? ({ ...b, ...patch } as TemplateButton) : b)) })

  const validate = () => {
    const e: Record<string, string> = {}
    if (!/^[a-z0-9_]{1,512}$/.test(s.name)) e.name = "Use lowercase letters, numbers and underscores only."
    if (!s.body.trim()) e.body = "The message body is required."
    if (s.body.length > LIMITS.body) e.body = t("Keep the body under {count} characters.", { count: LIMITS.body })
    if (/^\s*\{\{|\}\}\s*$/.test(s.body)) e.body = "Meta rejects bodies that start or end with a variable."
    if (s.carousel) {
      const problem = carouselProblem(s.carousel, false)
      if (problem) e.cards = problem
    } else if (s.buttons.some((b) => b.type === "URL" && b.url.includes("{{") && !b.example?.[0]?.trim())) e.buttons = "Give a sample of the full address, so Meta can review the link."
    if (!s.carousel && s.headerFormat === "TEXT" && !s.headerText.trim()) e.header = "Add header text or choose no header."
    if (s.carousel) delete e.header
    else if (headerVars.length > 1) e.header = "WhatsApp allows one variable in the header."
    else if (headerVars.length && !s.samples[HEADER_SAMPLE]?.trim()) e.header = "Give a sample value for the header variable so Meta can review it."
    if (vars.some((v) => !s.samples[v]?.trim())) e.samples = "Give a sample value for every variable so Meta can review it."
    setErrors(e)
    return Object.keys(e).length === 0
  }

  /** `submit` false keeps a DRAFT (no Meta call); true sends it to Meta for review (needs a connected number). */
  const save = async (submit: boolean) => {
    if (!s.name || !/^[a-z0-9_]{1,512}$/.test(s.name)) {
      setErrors({ name: "Use lowercase letters, numbers and underscores only." })
      return
    }
    if (submit && !validate()) return
    const cards = s.carousel && carouselProblem(s.carousel, true)
    if (cards) {
      setErrors({ cards })
      return
    }
    setSaving(submit ? "submit" : "draft")
    try {
      const saved = editingId
        ? await messageTemplatesApi.update(editingId, { category: s.category, components, allow_category_change: true, submit })
        : await messageTemplatesApi.create({ name: s.name, category: s.category, language: s.language, components, allow_category_change: true, submit })
      const sentToMeta = !!saved?.meta_template_id
      toast.success(
        t(submitted ? "Template updated and resubmitted for review" : sentToMeta ? "Template submitted to Meta for review" : "Draft saved. Submit it for review when you are ready."),
      )
      router.push("/campaigns/templates/your")
    } catch (err) {
      if (err instanceof ApiError && err.errors) setErrors(Object.fromEntries(Object.entries(err.errors).map(([k, v]) => [k, v[0]])))
      toast.error(t(errorMessage(err)))
    } finally {
      setSaving(null)
    }
  }

  const writeWithAi = async () => {
    setAiBusy(true)
    try {
      const r = await aiApi.campaignCopy({ brief: prompt.trim(), category: s.category, tone, language: s.language })
      // The writer may use named placeholders ({{name}}); this editor numbers them ({{1}}, {{2}} …).
      const named: string[] = []
      const body = r.body.replace(/\{\{\s*([^}\s]+)\s*\}\}/g, (m: string, k: string) => {
        if (/^\d+$/.test(k)) return m
        if (!named.includes(k)) named.push(k)
        return `{{${named.indexOf(k) + 1}}}`
      })
      set({ body: body.slice(0, LIMITS.body), ...(r.footer && !s.footer.trim() ? { footer: r.footer.slice(0, LIMITS.footer) } : {}) })
      setAiOpen(false)
    } catch (err) {
      toast.error(t(isAiUnavailable(err) ? AI_NOT_CONFIGURED : errorMessage(err)))
    } finally {
      setAiBusy(false)
    }
  }

  const counter = (n: number, max: number) => <span className={cn("tabular-nums", n > max ? "text-danger" : "text-muted")}>{n}/{max}</span>

  return (
    <>
      <PageHeader
        back="/campaigns/templates/your"
        title={editingId ? "Edit template" : "New template"}
        description="Meta reviews every template before it can be sent. Clear, specific copy gets approved fastest."
        actions={
          submitted ? (
            <Button loading={saving === "submit"} disabled={!!saving} onClick={() => save(true)}>
              Save and resubmit
            </Button>
          ) : (
            <>
              <Button variant="outline" loading={saving === "draft"} disabled={!!saving} onClick={() => save(false)}>
                Save draft
              </Button>
              <Button
                loading={saving === "submit"}
                disabled={!!saving || connected !== true}
                title={connected === false ? t("Connect a WhatsApp number to submit templates") : undefined}
                onClick={() => save(true)}
              >
                Submit for review
              </Button>
            </>
          )
        }
      />
      {connected === false && !submitted && <ConnectWhatsAppNotice className="mb-5" />}
      <div className="grid grid-cols-1 gap-6 lg:grid-cols-[1fr_340px]">
        <div className="space-y-5">
          <Card>
            <CardHeader title="Basics" />
            <CardBody className="grid grid-cols-1 gap-4 sm:grid-cols-3">
              <Field label="Name" error={errors.name} hint="e.g. order_shipped_v2" className="sm:col-span-3" required>
                <Input
                  value={s.name}
                  disabled={!!editingId}
                  onChange={(e) => set({ name: e.target.value.toLowerCase().replace(/\s+/g, "_").replace(/[^a-z0-9_]/g, "") })}
                />
              </Field>
              <Field label="Category" className="sm:col-span-2">
                <Tabs<State["category"]>
                  size="sm"
                  value={s.category}
                  onChange={(category) => set({ category, ...(category === "AUTHENTICATION" ? { carousel: null } : {}) })}
                  items={[
                    { value: "MARKETING", label: "Marketing" },
                    { value: "UTILITY", label: "Utility" },
                    { value: "AUTHENTICATION", label: "Authentication" },
                  ]}
                />
              </Field>
              <Field label="Language">
                <Select value={s.language} onChange={(e) => set({ language: e.target.value })} disabled={!!editingId}>
                  {LANGUAGES.map(([v, l]) => (
                    <option key={v} value={v}>
                      {l}
                    </option>
                  ))}
                </Select>
              </Field>
              {s.category !== "AUTHENTICATION" && (
                <Field label="Format" className="sm:col-span-3" hint={s.carousel ? "A message with 2 to 10 cards, each with a picture or video and buttons." : undefined}>
                  <Tabs<"standard" | "carousel">
                    size="sm"
                    value={s.carousel ? "carousel" : "standard"}
                    onChange={(f) => set({ carousel: f === "carousel" ? (s.carousel ?? blankCarousel()) : null })}
                    items={[
                      { value: "standard", label: "One message" },
                      { value: "carousel", label: "Carousel" },
                    ]}
                  />
                </Field>
              )}
            </CardBody>
          </Card>

          {!s.carousel && (
          <Card>
            <CardHeader title="Header" description="Optional. A title line or a photo, video or document." />
            <CardBody className="space-y-3">
              <Tabs<HeaderFormat>
                size="sm"
                value={s.headerFormat}
                onChange={(headerFormat) => set({ headerFormat, headerMedia: "" })}
                items={[
                  { value: "NONE", label: "None" },
                  { value: "TEXT", label: "Text" },
                  { value: "IMAGE", label: "Image" },
                  { value: "VIDEO", label: "Video" },
                  { value: "DOCUMENT", label: "Document" },
                ]}
              />
              {s.headerFormat === "TEXT" && (
                <Field error={errors.header} hint={counter(s.headerText.length, LIMITS.header)}>
                  <Input value={s.headerText} maxLength={LIMITS.header} onChange={(e) => set({ headerText: e.target.value })} placeholder="Your order is on its way" />
                </Field>
              )}
              {headerVars.length > 0 && (
                <Input
                  aria-label="Sample for the header variable"
                  placeholder={t("Sample for {var} in the header", { var: `{{${headerVars[0]}}}` })}
                  value={s.samples[HEADER_SAMPLE] ?? ""}
                  onChange={(e) => set({ samples: { ...s.samples, [HEADER_SAMPLE]: e.target.value } })}
                />
              )}
              {["IMAGE", "VIDEO", "DOCUMENT"].includes(s.headerFormat) && (
                <Field hint="Meta looks at this file during the review. You can send another one with each campaign.">
                  <MediaField label="Header file" format={s.headerFormat} value={s.headerMedia} onChange={(headerMedia) => set({ headerMedia })} />
                </Field>
              )}
            </CardBody>
          </Card>
          )}

          <Card>
            <CardHeader
              title="Body"
              action={
                ai.configured ? (
                  <Button variant="ghost" size="sm" className="text-accent" onClick={() => setAiOpen(true)}>
                    <Sparkles /> Write with AI
                  </Button>
                ) : undefined
              }
            />
            <CardBody className="space-y-3">
              <div className="flex flex-wrap gap-1 rounded-lg bg-surface-2/60 p-1">
                <Button variant="ghost" size="icon-sm" aria-label="Bold" onClick={() => wrap("*")}>
                  <Bold />
                </Button>
                <Button variant="ghost" size="icon-sm" aria-label="Italic" onClick={() => wrap("_")}>
                  <Italic />
                </Button>
                <Button variant="ghost" size="icon-sm" aria-label="Strikethrough" onClick={() => wrap("~")}>
                  <Strikethrough />
                </Button>
                <Button variant="ghost" size="sm" onClick={addVar}>
                  <Braces /> Add variable
                </Button>
              </div>
              <Field error={errors.body} hint={counter(s.body.length, LIMITS.body)}>
                <Textarea
                  ref={body}
                  value={s.body}
                  onChange={(e) => set({ body: e.target.value })}
                  className="min-h-[160px]"
                  placeholder={"Hi {{1}}, your order {{2}} has shipped and should arrive by Friday."}
                />
              </Field>
              <AnimatePresence>
                {vars.length > 0 && (
                  <motion.div initial={{ opacity: 0, height: 0 }} animate={{ opacity: 1, height: "auto" }} exit={{ opacity: 0, height: 0 }} className="overflow-hidden">
                    <p className="mb-2 text-[13px] font-medium"><T>Sample values for review</T></p>
                    <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                      {vars.map((v) => (
                        <Input key={v} aria-label={t("Sample for {var}", { var: v })} placeholder={t("Sample for {var}", { var: `{{${v}}}` })} value={s.samples[v] ?? ""} onChange={(e) => set({ samples: { ...s.samples, [v]: e.target.value } })} />
                      ))}
                    </div>
                    {errors.samples && <p className="mt-1 text-xs text-danger">{t(errors.samples)}</p>}
                  </motion.div>
                )}
              </AnimatePresence>
            </CardBody>
          </Card>

          {s.carousel ? (
            <CarouselEditor value={s.carousel} onChange={(carousel) => { set({ carousel }); if (errors.cards) setErrors((prev) => { const next = { ...prev }; delete next.cards; return next }) }} error={errors.cards} />
          ) : (
          <>
          <Card>
            <CardHeader title="Footer" description="Optional small print, like how to opt out." />
            <CardBody>
              <Field hint={counter(s.footer.length, LIMITS.footer)}>
                <Input value={s.footer} maxLength={LIMITS.footer} onChange={(e) => set({ footer: e.target.value })} placeholder="Reply STOP to unsubscribe" />
              </Field>
            </CardBody>
          </Card>

          <Card>
            <CardHeader title="Buttons" description="Up to 10, of which 2 websites, 1 call and 1 copy code. Quick replies come back to your inbox as messages." />
            <CardBody className="space-y-3">
              <AnimatePresence initial={false}>
                {s.buttons.map((b, i) => (
                  <motion.div key={i} layout initial={{ opacity: 0, y: -6 }} animate={{ opacity: 1, y: 0 }} exit={{ opacity: 0, x: 20 }} className="flex flex-wrap items-center gap-2 rounded-xl border border-border p-2.5">
                    <span className="w-24 text-xs font-medium text-muted">{t(b.type === "QUICK_REPLY" ? "Quick reply" : b.type === "URL" ? "Website" : b.type === "PHONE_NUMBER" ? "Call" : "Copy code")}</span>
                    {b.type !== "COPY_CODE" && (
                      <Input className="h-9 flex-1" maxLength={LIMITS.button} placeholder="Button text" value={b.text ?? ""} onChange={(e) => setButton(i, { text: e.target.value })} aria-label="Button text" />
                    )}
                    {b.type === "URL" && <Input className="h-9 flex-1" placeholder="https://" value={b.url} onChange={(e) => setButton(i, { url: e.target.value } as Partial<TemplateButton>)} aria-label="URL" />}
                    {b.type === "URL" && b.url.includes("{{") && (
                      <Input className="order-last h-9 w-full" placeholder="Sample of the full address, for Meta's review" value={b.example?.[0] ?? ""} onChange={(e) => setButton(i, { example: [e.target.value] } as Partial<TemplateButton>)} aria-label="Sample address" />
                    )}
                    {b.type === "PHONE_NUMBER" && (
                      <Input className="h-9 flex-1" placeholder="+14155550100" value={b.phone_number} onChange={(e) => setButton(i, { phone_number: e.target.value } as Partial<TemplateButton>)} aria-label="Phone number" />
                    )}
                    {b.type === "COPY_CODE" && (
                      <Input className="h-9 flex-1" placeholder="Sample code" value={b.example ?? ""} onChange={(e) => setButton(i, { example: e.target.value } as Partial<TemplateButton>)} aria-label="Sample code" />
                    )}
                    <Button variant="ghost" size="icon-sm" aria-label="Remove button" onClick={() => set({ buttons: s.buttons.filter((_, j) => j !== i) })}>
                      <Trash2 />
                    </Button>
                  </motion.div>
                ))}
              </AnimatePresence>
              {errors.buttons && <p className="text-xs text-danger">{t(errors.buttons)}</p>}
              <div className="flex flex-wrap gap-2">
                <Button variant="outline" size="sm" onClick={() => addButton("QUICK_REPLY")}>
                  <Reply /> Quick reply
                </Button>
                <Button variant="outline" size="sm" onClick={() => addButton("URL")}>
                  <Link2 /> Website
                </Button>
                <Button variant="outline" size="sm" onClick={() => addButton("PHONE_NUMBER")}>
                  <Phone /> Call
                </Button>
                {s.category !== "UTILITY" && (
                  <Button variant="outline" size="sm" onClick={() => addButton("COPY_CODE")}>
                    <Copy /> Copy code
                  </Button>
                )}
                {s.buttons.length === 0 && <span className="self-center text-xs text-muted"><Plus className="inline size-3" /> <T>Add a button</T></span>}
              </div>
            </CardBody>
          </Card>
          </>
          )}
        </div>
        <aside className="lg:sticky lg:top-24 lg:self-start">
          <p className="mb-3 text-center text-[13px] text-muted"><T>Live preview</T></p>
          <WhatsAppPreview components={components} variables={s.samples} cards={s.carousel?.cards.map((c) => ({ vars: c.samples }))} />
        </aside>
      </div>
      <Dialog
        open={aiOpen}
        onClose={() => setAiOpen(false)}
        title="Write the body with AI"
        description="Describe the offer or update. You can edit the draft afterwards."
        footer={
          <>
            <Button variant="ghost" onClick={() => setAiOpen(false)}>
              Cancel
            </Button>
            <Button variant="accent" loading={aiBusy} disabled={prompt.trim().length < 5} onClick={writeWithAi}>
              <Wand2 /> Write draft
            </Button>
          </>
        }
      >
        <div className="space-y-3">
          <Textarea value={prompt} onChange={(e) => setPrompt(e.target.value)} placeholder="20% off all sneakers this weekend for returning customers" />
          <Field label="Tone">
            <Select value={tone} onChange={(e) => setTone(e.target.value as AiTone)}>
              <option value="friendly">Friendly</option>
              <option value="professional">Professional</option>
              <option value="urgent">Urgent</option>
              <option value="playful">Playful</option>
            </Select>
          </Field>
        </div>
      </Dialog>
    </>
  )
}

export function TemplateEditorView() {
  const params = useSearchParams()
  const id = params.get("id")
  const from = params.get("from")
  const existing = useQuery({ queryKey: ["templates", id], queryFn: () => messageTemplatesApi.get(id!), enabled: !!id })
  const catalog = useQuery({ queryKey: ["template-catalog", from], queryFn: () => templateCatalogApi.get(from!), enabled: !!from && !id })
  const q = id ? existing : from ? catalog : null

  if (q?.isLoading)
    return (
      <div className="space-y-4">
        <Skeleton className="h-10 w-64" />
        <Skeleton className="h-64 w-full" />
      </div>
    )
  if (q?.error) return <ErrorState error={q.error} onRetry={() => q.refetch()} />

  const source = existing.data?.components ?? catalog.data?.components
  if (source && hasMore(source))
    return (
      <>
        <PageHeader
          back="/campaigns/templates/your"
          title={existing.data?.name ?? catalog.data?.name ?? "Template"}
          description="This template has parts this editor can't change, like a form button or a limited-time offer. Edit it in Meta's WhatsApp Manager, then sync your templates."
        />
        <div className="mx-auto max-w-sm">
          <WhatsAppPreview components={source} />
        </div>
      </>
    )

  const initial: State = existing.data
    ? fromComponents(existing.data.components, existing.data as Partial<State>)
    : catalog.data
      ? fromComponents(catalog.data.components, { name: catalog.data.name, category: (catalog.data.category as State["category"]) ?? "MARKETING", language: catalog.data.language })
      : fromComponents([], {})
  return <Editor key={id ?? from ?? "new"} initial={initial} editingId={id} submitted={!!existing.data?.meta_template_id} />
}
