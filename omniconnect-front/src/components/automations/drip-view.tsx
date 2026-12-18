"use client"

import { useCallback, useEffect, useMemo, useState } from "react"
import Link from "next/link"
import { useRouter } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { AnimatePresence, motion } from "framer-motion"
import { AlertTriangle, Clock, MessageSquareText, Pause, Pencil, Play, Plus, Trash2, UserPlus, Users } from "lucide-react"
import { dripsApi, sequencesApi, type DripBody, type SequenceBody } from "@/api/automations.api"
import { messageTemplatesApi } from "@/api/templates.api"
import { contactsApi } from "@/api/contacts.api"
import { mediaMaterialsApi, textMaterialsApi, type MediaType } from "@/api/settings.api"
import { http } from "@/lib/http"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input, Select, Textarea } from "@/components/ui/input"
import { Switch } from "@/components/ui/switch"
import { Badge, StatusBadge } from "@/components/ui/badge"
import { CrudSection } from "@/components/shared/crud-page"
import { PageHeader } from "@/components/shared/page-header"
import { AutomationsNav } from "@/components/automations/automations-nav"
import { useMutate } from "@/hooks/use-mutate"
import { formatNumber, timeAgo, uid } from "@/lib/utils"
import { translate, useT } from "@/lib/i18n"
import type { Paginated } from "@/types/api"
import type { Drip, Sequence, SequenceStep } from "@/types/models"

type Kind = "drip" | "sequence"
type Item = Drip | Sequence
type DelayUnit = "minutes" | "hours" | "days"
type StepType = SequenceStep["step_type"]

/** One editable step; covers both drip messages and sequence steps. `text` is a new text material to create on save. */
interface Draft {
  id?: string
  step_type: StepType
  message_template_id: string
  text_material_id: string
  text: string
  media_material_id: string
  template_variables: Record<string, string>
  delay_value: number
  delay_unit: DelayUnit
  send_between_start: string
  send_between_end: string
  days_of_week: number[]
  is_enabled: boolean
}

const COPY = {
  drip: {
    title: "Drips",
    entity: "Drip",
    description: "A timed series of template messages. Enrol an audience from a drip campaign and each step goes out on schedule.",
    stepHint: "Drips run outside the 24-hour window, so every step is an approved template.",
  },
  sequence: {
    title: "Sequences",
    entity: "Sequence",
    description: "Follow-ups for one contact at a time: started by a rule (for example after a purchase or a chatbot hand-off) or enrolled by hand.",
    stepHint: "Text and media steps only send while the 24-hour window is open; use a template for anything later.",
  },
}

const DAYS = ["Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun"]
const STEP_TYPES: { value: StepType; label: string }[] = [
  { value: "text", label: "Text message" },
  { value: "template", label: "Template" },
  { value: "image", label: "Image" },
  { value: "video", label: "Video" },
  { value: "sticker", label: "Sticker" },
]

const blank = (kind: Kind, first: boolean): Draft => ({
  step_type: kind === "drip" ? "template" : "text",
  message_template_id: "",
  text_material_id: "",
  text: "",
  media_material_id: "",
  template_variables: {},
  delay_value: first ? 0 : 1,
  delay_unit: first ? "minutes" : "days",
  send_between_start: "",
  send_between_end: "",
  days_of_week: [],
  is_enabled: true,
})

const hhmm = (v?: string | null) => (v ? v.slice(0, 5) : "")

function toDrafts(kind: Kind, item: Item | null): Draft[] {
  const steps = (kind === "drip" ? (item as Drip | null)?.messages : (item as Sequence | null)?.steps) ?? []
  if (!steps.length) return [blank(kind, true)]
  return [...steps]
    .sort((a, b) => a.sort_order - b.sort_order)
    .map((s) => {
      const seq = s as SequenceStep
      return {
        id: s.id,
        step_type: kind === "drip" ? "template" : seq.step_type,
        message_template_id: s.message_template_id ?? "",
        text_material_id: seq.text_material_id ?? "",
        text: "",
        media_material_id: seq.media_material_id ?? "",
        template_variables: (s.template_variables as Record<string, string> | null) ?? {},
        delay_value: s.delay_value ?? 0,
        delay_unit: (s.delay_unit ?? "minutes") as DelayUnit,
        send_between_start: hhmm(s.send_between_start),
        send_between_end: hhmm(s.send_between_end),
        days_of_week: Array.isArray(s.days_of_week) ? s.days_of_week : [],
        is_enabled: s.is_enabled !== false,
      }
    })
}

function stepProblem(kind: Kind, s: Draft, i: number): string | null {
  const n = i + 1
  if (s.step_type === "template" && !s.message_template_id) return translate("Step {n}: choose an approved template.", { n })
  if (kind === "sequence" && s.step_type === "text" && !s.text_material_id && !s.text.trim()) return translate("Step {n}: write the message or pick saved text.", { n })
  if (kind === "sequence" && ["image", "video", "sticker"].includes(s.step_type) && !s.media_material_id) return translate("Step {n}: choose a file.", { n })
  if ((s.send_between_start && !s.send_between_end) || (!s.send_between_start && s.send_between_end)) return translate("Step {n}: set both ends of the send window.", { n })
  return null
}

const placeholdersOf = (text?: string) => Array.from(new Set(Array.from((text ?? "").matchAll(/\{\{\s*([\w.]+)\s*\}\}/g)).map((m) => m[1])))

function TemplateVariables({ templateId, value, onChange }: { templateId: string; value: Record<string, string>; onChange: (v: Record<string, string>) => void }) {
  const t = useQuery({ queryKey: ["templates", templateId], queryFn: () => messageTemplatesApi.get(templateId), enabled: !!templateId })
  const names = placeholdersOf(t.data?.components?.find((c) => c.type === "BODY")?.text)
  if (!names.length) return null
  return (
    <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
      {names.map((p) => (
        <Field key={p} label={`{{${p}}}`} hint="Text, or {{contact.name}} / {{contact.attributes.city}}">
          <Input className="h-9" value={value[p] ?? ""} onChange={(e) => onChange({ ...value, [p]: e.target.value })} />
        </Field>
      ))}
    </div>
  )
}

function MediaPicker({ type, value, onChange }: { type: StepType; value: string; onChange: (v: string) => void }) {
  const t = useT()
  const media = useQuery({ queryKey: ["media-materials", type, "titles"], queryFn: () => mediaMaterialsApi.titles(type as MediaType) })
  const list = Array.isArray(media.data) ? media.data : []
  return (
    <Field hint={list.length || media.isLoading ? undefined : <>{t("No {type} files yet. Upload one in", { type: t(type) })} <Link className="text-primary underline" href="/settings/materials">{t("materials")}</Link>.</>}>
      <Select aria-label={t("File")} value={value} onChange={(e) => onChange(e.target.value)}>
        <option value="">Choose a file</option>
        {list.map((m) => (
          <option key={m.id} value={m.id}>
            {m.title}
          </option>
        ))}
      </Select>
    </Field>
  )
}

function StepsEditor({ kind, open, item, onClose }: { kind: Kind; open: boolean; item: Item | null; onClose: () => void }) {
  const t = useT()
  const [name, setName] = useState("")
  const [stopOnReply, setStopOnReply] = useState(true)
  const [active, setActive] = useState(true)
  const [steps, setSteps] = useState<Draft[]>([])
  const templates = useQuery({ queryKey: ["templates", "names", "approved"], queryFn: () => http.get<{ id: string; name: string; language: string; status?: string }[]>("/message-templates/names", { approved_only: 1 }), enabled: open })
  const texts = useQuery({ queryKey: ["text-materials", "titles"], queryFn: textMaterialsApi.titles, enabled: open && kind === "sequence" })
  const full = useQuery({ queryKey: [kind, item?.id], queryFn: () => (kind === "drip" ? dripsApi.get(item!.id) : sequencesApi.get(item!.id)), enabled: open && !!item })

  useEffect(() => {
    if (!open) return
    const src = (full.data as Item | undefined) ?? item
    // Reset the editor whenever it opens or the full record arrives.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setName(src?.name ?? "")
    setStopOnReply(src?.stop_on_reply ?? true)
    setActive(src?.is_active ?? true)
    setSteps(toDrafts(kind, src ?? null))
  }, [open, item, full.data, kind])

  const problem = steps.map((s, i) => stepProblem(kind, s, i)).find(Boolean) ?? null

  const save = useMutate(
    async () => {
      const common = (s: Draft, i: number) => ({
        sort_order: i + 1,
        is_enabled: s.is_enabled,
        template_variables: Object.keys(s.template_variables).length ? s.template_variables : null,
        delay_value: Math.max(0, Math.floor(Number(s.delay_value) || 0)),
        delay_unit: s.delay_unit,
        send_between_start: s.send_between_start || null,
        send_between_end: s.send_between_end || null,
        days_of_week: s.days_of_week.length ? [...s.days_of_week].sort() : null,
      })
      if (kind === "drip") {
        const body: DripBody = {
          name: name.trim(),
          stop_on_reply: stopOnReply,
          is_active: active,
          messages: steps.map((s, i) => ({ ...(s.id ? { id: s.id } : {}), ...common(s, i), message_template_id: s.message_template_id })),
        }
        return item ? dripsApi.update(item.id, body) : dripsApi.create(body)
      }
      // Free text typed into a step is stored as a text material first (sequence steps reference materials).
      const resolved = await Promise.all(
        steps.map(async (s, i) => {
          if (s.step_type !== "text" || s.text_material_id || !s.text.trim()) return s
          const m = await textMaterialsApi.create({ title: `${name.trim().slice(0, 100)} · step ${i + 1} · ${uid().slice(0, 4)}`, content: s.text.trim() })
          return { ...s, text_material_id: m.id }
        }),
      )
      const body: SequenceBody = {
        name: name.trim(),
        stop_on_reply: stopOnReply,
        is_active: active,
        steps: resolved.map((s, i) => ({
          ...common(s, i),
          step_type: s.step_type,
          text_material_id: s.step_type === "text" ? s.text_material_id : null,
          message_template_id: s.step_type === "template" ? s.message_template_id : null,
          media_material_id: ["image", "video", "sticker"].includes(s.step_type) ? s.media_material_id : null,
        })),
      }
      return item ? sequencesApi.update(item.id, body) : sequencesApi.create(body)
    },
    { success: `${COPY[kind].entity} saved`, invalidate: [[kind], ["text-materials"]], onSuccess: onClose },
  )
  const set = (i: number, p: Partial<Draft>) => setSteps((s) => s.map((x, j) => (j === i ? { ...x, ...p } : x)))
  const approved = (Array.isArray(templates.data) ? templates.data : []).filter((t) => !t.status || t.status === "APPROVED")

  return (
    <Dialog
      open={open}
      onClose={onClose}
      size="lg"
      title={item ? (kind === "drip" ? "Edit drip" : "Edit sequence") : kind === "drip" ? "New drip" : "New sequence"}
      description={COPY[kind].stepHint}
      footer={
        <>
          {problem && <p className="mr-auto self-center text-xs text-warning">{t(problem)}</p>}
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button loading={save.isPending} disabled={!name.trim() || !steps.length || !!problem} onClick={() => save.mutate(undefined)}>
            Save
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        <Field label="Name" required>
          <Input value={name} onChange={(e) => setName(e.target.value)} placeholder="New customer onboarding" />
        </Field>
        <div className="flex flex-wrap gap-x-6 gap-y-2 text-sm">
          <label className="flex items-center gap-2">
            <Switch checked={stopOnReply} onCheckedChange={setStopOnReply} label={t("Stop when the contact replies")} /> {t("Stop when the contact replies")}
          </label>
          <label className="flex items-center gap-2">
            <Switch checked={active} onCheckedChange={setActive} label={t("Active")} /> {active ? t("Active") : t("Paused")}
          </label>
        </div>
        {kind === "drip" && templates.isSuccess && !approved.length && (
          <p className="rounded-lg bg-warning-soft p-3 text-sm text-warning">
            {t("You have no approved templates yet.")} <Link className="font-medium underline" href="/campaigns/templates/your">{t("Create a template")}</Link> {t("and wait for Meta's approval first.")}
          </p>
        )}
        <ol className="relative space-y-3 pl-8">
          <span className="absolute bottom-4 left-[13px] top-4 w-px bg-border" aria-hidden />
          <AnimatePresence initial={false}>
            {steps.map((s, i) => (
              <motion.li key={s.id ?? `new-${i}`} layout initial={{ opacity: 0, y: -8 }} animate={{ opacity: 1, y: 0 }} exit={{ opacity: 0, x: 20 }} className="relative">
                <span className="absolute -left-8 top-3 flex size-7 items-center justify-center rounded-full bg-lagoon text-xs font-semibold text-white">{i + 1}</span>
                <div className="space-y-2 rounded-xl border border-border bg-surface p-3">
                  <div className="flex flex-wrap items-center gap-2 text-sm">
                    <Clock className="size-4 text-muted" />
                    {i === 0 ? t("Send") : t("Then wait")}
                    <Input type="number" min={0} className="h-9 w-20" aria-label={t("Delay")} value={s.delay_value} onChange={(e) => set(i, { delay_value: Number(e.target.value) })} />
                    <Select className="h-9 w-28" aria-label={t("Delay unit")} value={s.delay_unit} onChange={(e) => set(i, { delay_unit: e.target.value as DelayUnit })}>
                      <option value="minutes">minutes</option>
                      <option value="hours">hours</option>
                      <option value="days">days</option>
                    </Select>
                    {i === 0 ? t("after enrolment") : t("and send")}
                    <span className="ml-auto flex items-center gap-1">
                      <Switch checked={s.is_enabled} onCheckedChange={(v) => set(i, { is_enabled: v })} label={t("Step {n} enabled", { n: i + 1 })} />
                      <Button variant="ghost" size="icon-sm" aria-label="Remove step" disabled={steps.length === 1} onClick={() => setSteps(steps.filter((_, j) => j !== i))}>
                        <Trash2 />
                      </Button>
                    </span>
                  </div>
                  {kind === "sequence" && (
                    <Select aria-label={t("Step type")} value={s.step_type} onChange={(e) => set(i, { step_type: e.target.value as StepType, media_material_id: "" })}>
                      {STEP_TYPES.map((t) => (
                        <option key={t.value} value={t.value}>
                          {t.label}
                        </option>
                      ))}
                    </Select>
                  )}
                  {s.step_type === "template" && (
                    <>
                      <Select aria-label={t("Template")} value={s.message_template_id} onChange={(e) => set(i, { message_template_id: e.target.value, template_variables: {} })}>
                        <option value="">Choose an approved template</option>
                        {approved.map((t) => (
                          <option key={t.id} value={t.id}>
                            {t.name} ({t.language})
                          </option>
                        ))}
                      </Select>
                      <TemplateVariables templateId={s.message_template_id} value={s.template_variables} onChange={(v) => set(i, { template_variables: v })} />
                    </>
                  )}
                  {kind === "sequence" && s.step_type === "text" && (
                    <>
                      <Select aria-label={t("Saved text")} value={s.text_material_id} onChange={(e) => set(i, { text_material_id: e.target.value })}>
                        <option value="">Write a new message</option>
                        {(Array.isArray(texts.data) ? texts.data : []).map((t) => (
                          <option key={t.id} value={t.id}>
                            {t.title}
                          </option>
                        ))}
                      </Select>
                      {!s.text_material_id && (
                        <Textarea aria-label={t("Message")} className="min-h-[64px]" value={s.text} onChange={(e) => set(i, { text: e.target.value })} placeholder="How is everything going with your order?" />
                      )}
                    </>
                  )}
                  {kind === "sequence" && ["image", "video", "sticker"].includes(s.step_type) && (
                    <MediaPicker type={s.step_type} value={s.media_material_id} onChange={(v) => set(i, { media_material_id: v })} />
                  )}
                  <details className="text-sm">
                    <summary className="cursor-pointer text-xs text-muted">{t("Send window")} {s.send_between_start || s.days_of_week.length ? t("(set)") : t("(any time)")}</summary>
                    <div className="mt-2 flex flex-wrap items-center gap-2">
                      {t("Only between")}
                      <Input type="time" className="h-9 w-28" aria-label={t("From")} value={s.send_between_start} onChange={(e) => set(i, { send_between_start: e.target.value })} />
                      {t("and")}
                      <Input type="time" className="h-9 w-28" aria-label={t("To")} value={s.send_between_end} onChange={(e) => set(i, { send_between_end: e.target.value })} />
                    </div>
                    <div className="mt-2 flex flex-wrap gap-1.5">
                      {DAYS.map((d, j) => {
                        const day = j + 1
                        const on = s.days_of_week.includes(day)
                        return (
                          <button
                            key={d}
                            type="button"
                            aria-pressed={on}
                            onClick={() => set(i, { days_of_week: on ? s.days_of_week.filter((x) => x !== day) : [...s.days_of_week, day] })}
                            className={on ? "rounded-md bg-primary px-2 py-1 text-xs font-medium text-primary-fg" : "rounded-md bg-surface-2 px-2 py-1 text-xs font-medium text-muted"}
                          >
                            {t(d)}
                          </button>
                        )
                      })}
                      <span className="self-center text-xs text-muted">{t("No days selected = every day")}</span>
                    </div>
                  </details>
                </div>
              </motion.li>
            ))}
          </AnimatePresence>
        </ol>
        <Button variant="outline" size="sm" disabled={steps.length >= 50} onClick={() => setSteps([...steps, blank(kind, false)])}>
          <Plus /> Add step
        </Button>
      </div>
    </Dialog>
  )
}

function EnrollDialog({ sequence, onClose }: { sequence: Sequence | null; onClose: () => void }) {
  const t = useT()
  const [search, setSearch] = useState("")
  const [picked, setPicked] = useState<Map<string, string>>(new Map())
  const contacts = useQuery({ queryKey: ["contacts", "enroll", search], queryFn: () => contactsApi.list({ search, per_page: 20 }), enabled: !!sequence })
  const enroll = useMutate(() => sequencesApi.enroll(sequence!.id, Array.from(picked.keys())), {
    success: (r) => (r.enrolled === 1 ? "1 contact enrolled" : translate("{count} contacts enrolled", { count: r.enrolled })),
    invalidate: [["sequence"]],
    onSuccess: onClose,
  })
  const togglePick = (id: string, name: string) =>
    setPicked((m) => {
      const n = new Map(m)
      if (n.has(id)) n.delete(id)
      else n.set(id, name)
      return n
    })
  return (
    <Dialog
      open={!!sequence}
      onClose={onClose}
      title={t("Enrol contacts in {name}", { name: sequence?.name ?? "" })}
      description="Each contact starts at step 1 now. A contact already in another sequence is moved to this one."
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button loading={enroll.isPending} disabled={!picked.size} onClick={() => enroll.mutate(undefined)}>
            Enrol {picked.size || ""}
          </Button>
        </>
      }
    >
      <div className="space-y-3">
        <Input value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Search contacts by name or number" aria-label="Search contacts" />
        {picked.size > 0 && (
          <div className="flex flex-wrap gap-1">
            {Array.from(picked.entries()).map(([id, n]) => (
              <Badge key={id} tone="primary">
                {n}
              </Badge>
            ))}
          </div>
        )}
        <ul className="max-h-72 divide-y divide-border overflow-y-auto rounded-lg border border-border">
          {(contacts.data?.items ?? []).map((c) => (
            <li key={c.id}>
              <label className="flex cursor-pointer items-center gap-3 px-3 py-2 text-sm hover:bg-surface-2">
                <input type="checkbox" checked={picked.has(c.id)} onChange={() => togglePick(c.id, c.name || c.wa_id || c.id)} />
                <span className="font-medium">{c.name || t("Unnamed")}</span>
                <span className="ml-auto text-xs text-muted">{c.wa_id ?? c.phone}</span>
              </label>
            </li>
          ))}
          {contacts.isSuccess && !contacts.data.items.length && <li className="px-3 py-4 text-center text-sm text-muted">{t("No contacts found.")}</li>}
        </ul>
      </div>
    </Dialog>
  )
}

/** Drips and template steps need a connected number and approved templates; say so before the user builds one. */
function SetupNotice({ kind }: { kind: Kind }) {
  const t = useT()
  const channel = useQuery({
    queryKey: ["waba", "channel-status", "cached"],
    queryFn: () => http.get<{ connected: boolean }>("/settings/whatsapp-business-account/channel-status", { cached: 1 }),
    staleTime: 60_000,
    retry: false,
  })
  const templates = useQuery({
    queryKey: ["templates", "names", "approved"],
    queryFn: () => http.get<{ id: string; name: string; language: string; status?: string }[]>("/message-templates/names", { approved_only: 1 }),
    staleTime: 60_000,
  })
  const notConnected = channel.isSuccess && !channel.data?.connected
  const noTemplates = kind === "drip" && templates.isSuccess && !(Array.isArray(templates.data) ? templates.data : []).some((t) => !t.status || t.status === "APPROVED")
  if (!notConnected && !noTemplates) return null
  return (
    <div className="mb-4 flex gap-3 rounded-xl border border-warning/40 bg-warning-soft p-4 text-sm">
      <AlertTriangle className="mt-0.5 size-4 shrink-0 text-warning" />
      <div className="space-y-1">
        {notConnected ? (
          <>
            <p className="font-medium">{t("Connect a WhatsApp number first")}</p>
            <p className="text-muted">
              {kind === "drip" ? t("Drips send from your WhatsApp Business number, and templates are approved for that account.") : t("Sequences send from your WhatsApp Business number, and templates are approved for that account.")}{" "}
              <Link className="font-medium text-primary underline" href="/settings/channel">
                {t("Open Settings › WhatsApp channel")}
              </Link>
            </p>
          </>
        ) : (
          <>
            <p className="font-medium">{t("You need an approved template")}</p>
            <p className="text-muted">
              {t("Every drip step is a Meta-approved template.")}{" "}
              <Link className="font-medium text-primary underline" href="/campaigns/templates/your">
                {t("Create a template")}
              </Link>{" "}
              {t("and wait for approval, then build your drip.")}
            </p>
          </>
        )}
      </div>
    </div>
  )
}

export function DripView({ kind }: { kind: Kind }) {
  const t = useT()
  const c = COPY[kind]
  const [dialog, setDialog] = useState<{ open: boolean; item: Item | null }>({ open: false, item: null })
  const [enrolling, setEnrolling] = useState<Sequence | null>(null)
  const close = useCallback(() => setDialog({ open: false, item: null }), [])
  const closeEnroll = useCallback(() => setEnrolling(null), [])
  const router = useRouter()
  const api = useMemo(
    () => ({
      list: (p: Parameters<typeof dripsApi.list>[0]) => (kind === "drip" ? dripsApi.list(p) : sequencesApi.list(p)) as Promise<Paginated<Item>>,
      remove: kind === "drip" ? dripsApi.remove : sequencesApi.remove,
    }),
    [kind],
  )
  const setActive = useMutate((v: { id: string; is_active: boolean }) => (kind === "drip" ? dripsApi.update(v.id, { is_active: v.is_active }) : sequencesApi.update(v.id, { is_active: v.is_active })), {
    success: (r) => `${c.entity} ${(r as Item).is_active ? "resumed" : "paused"}`,
    invalidate: [[kind]],
  })
  const stepsOf = (r: Item) => (kind === "drip" ? (r as Drip).messages : (r as Sequence).steps) ?? []

  return (
    <>
      <PageHeader
        title={c.title}
        description={c.description}
        actions={
          <Button onClick={() => setDialog({ open: true, item: null })}>
            <Plus /> {kind === "drip" ? t("New drip") : t("New sequence")}
          </Button>
        }
      >
        <AutomationsNav />
      </PageHeader>
      <SetupNotice kind={kind} />
      <CrudSection<Item>
        queryKey={[kind]}
        api={api}
        entity={c.entity}
        onRowClick={(r) => setDialog({ open: true, item: r })}
        rowActions={(r) => [
          { label: "Edit steps", icon: <Pencil />, onSelect: () => setDialog({ open: true, item: r }) },
          { label: r.is_active ? "Pause" : "Resume", icon: r.is_active ? <Pause /> : <Play />, onSelect: () => setActive.mutate({ id: r.id, is_active: !r.is_active }) },
          kind === "sequence"
            ? { label: "Enrol contacts", icon: <UserPlus />, hidden: !r.is_active, onSelect: () => setEnrolling(r as Sequence) }
            : { label: "Enrol an audience", icon: <Users />, hidden: !r.is_active, onSelect: () => router.push(`/campaigns/new?type=drip&drip_id=${encodeURIComponent(r.id)}`) },
        ]}
        empty={{
          title: kind === "drip" ? "No drips yet" : "No sequences yet",
          description: kind === "drip" ? "Build a series of approved templates, then send it to an audience as a drip campaign." : "Build a follow-up, then start it from a rule or enrol contacts by hand.",
        }}
        columns={[
          { key: "name", header: c.entity, cell: (r) => <span className="font-medium">{r.name}</span> },
          {
            key: "steps",
            header: "Steps",
            cell: (r) => (
              <span className="inline-flex items-center gap-1.5 text-muted">
                <MessageSquareText className="size-3.5" /> {stepsOf(r).filter((s) => s.is_enabled !== false).length}
              </span>
            ),
          },
          ...(kind === "sequence"
            ? [
                {
                  key: "enrolled",
                  header: "In sequence",
                  hideOnMobile: true,
                  cell: (r: Item) => (
                    <span className="tabular-nums">
                      {formatNumber((r as Sequence).active_count ?? 0)}
                      <span className="text-xs text-muted"> / {t("{count} total", { count: formatNumber((r as Sequence).enrolled_count ?? 0) })}</span>
                    </span>
                  ),
                },
              ]
            : []),
          { key: "stop_on_reply", header: "Stops on reply", hideOnMobile: true, cell: (r) => <span className="text-muted">{r.stop_on_reply ? t("Yes") : t("No")}</span> },
          {
            key: "is_active",
            header: "Status",
            cell: (r) => (
              <span onClick={(e) => e.stopPropagation()} className="flex items-center gap-2">
                <Switch checked={r.is_active} disabled={setActive.isPending} onCheckedChange={(v) => setActive.mutate({ id: r.id, is_active: v })} label={r.is_active ? t("Pause {name}", { name: r.name }) : t("Resume {name}", { name: r.name })} />
                <StatusBadge status={r.is_active ? "active" : "paused"} />
              </span>
            ),
          },
          { key: "updated_at", header: "Updated", hideOnMobile: true, cell: (r) => <span className="text-muted">{timeAgo(r.updated_at ?? r.created_at)}</span> },
        ]}
      />
      {kind === "drip" && (
        <p className="mt-3 text-xs text-muted">
          {t("To send a drip, create a campaign and choose")} <span className="font-medium">{t("Drip")}</span> {t("as its type.")}{" "}
          <Link className="text-primary underline" href="/campaigns/new?type=drip">
            {t("New campaign")}
          </Link>
        </p>
      )}
      <StepsEditor kind={kind} open={dialog.open} item={dialog.item} onClose={close} />
      {kind === "sequence" && <EnrollDialog sequence={enrolling} onClose={closeEnroll} />}
    </>
  )
}

