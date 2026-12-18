"use client"

import { useCallback, useEffect, useMemo, useState } from "react"
import Link from "next/link"
import { useQuery } from "@tanstack/react-query"
import { AnimatePresence, motion } from "framer-motion"
import { ArrowDown, Copy, Lock, Pencil, Plus, Trash2, X, Zap } from "lucide-react"
import { toast } from "sonner"
import { rulesApi, botApi, sequencesApi, type RuleBody } from "@/api/automations.api"
import { messageTemplatesApi, templateCatalogApi } from "@/api/templates.api"
import { attributeKeysApi } from "@/api/contacts.api"
import { usersApi, teamsApi, notificationMaterialsApi, mediaMaterialsApi, type MediaType } from "@/api/settings.api"
import { googleApi } from "@/api/connectors.api"
import { AiBotSelect } from "@/components/ai/ai-bot-select"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input, Select, Textarea } from "@/components/ui/input"
import { Switch } from "@/components/ui/switch"
import { Badge } from "@/components/ui/badge"
import { ChipInput } from "@/components/shared/chip-input"
import { CrudSection } from "@/components/shared/crud-page"
import { PageHeader } from "@/components/shared/page-header"
import { confirm } from "@/components/shared/confirm"
import { AutomationsNav } from "@/components/automations/automations-nav"
import { useMutate } from "@/hooks/use-mutate"
import { formatNumber, humanize, timeAgo, uid } from "@/lib/utils"
import { T, translate, useT } from "@/lib/i18n"
import type { Rule, RuleCondition, RuleFilterConditions } from "@/types/models"

// ─── Vocabulary (AutomationRule::TRIGGER_TYPES / ACTION_TYPES, RuleFilter conditions) ──────────

const TRIGGERS = [
  { value: "new-message", label: "A customer sends a message" },
  { value: "attribute-added", label: "A contact attribute is set for the first time" },
  { value: "attribute-changed", label: "A contact attribute changes" },
  { value: "customer-is-unresponsive", label: "The customer doesn't reply to an agent" },
  { value: "payment-received", label: "A payment is received" },
] as const

const ACTIONS = [
  { value: "send-message", label: "Send a message" },
  { value: "send-template-message", label: "Send a template" },
  { value: "start-chatbot", label: "Start a chatbot" },
  { value: "start-ai-agent", label: "Hand over to the AI agent" },
  { value: "route-chat", label: "Assign the chat" },
  { value: "update-contact-attribute", label: "Update a contact attribute" },
  { value: "start-sequence", label: "Start a sequence" },
  { value: "send-notification", label: "Notify teammates" },
  { value: "send-catalog", label: "Send a library template's text" },
  { value: "send-payment-request", label: "Send a Razorpay payment request" },
  { value: "send-creem-payment-request", label: "Send a Creem payment request" },
  { value: "append-google-sheet", label: "Add a row to Google Sheets" },
] as const

const CONDITIONS = [
  { value: "incoming-message", label: "Message contains keywords" },
  { value: "message-type", label: "Message is of type" },
  { value: "contact-initiates-chat", label: "It's the contact's first message" },
  { value: "timestamp", label: "Time of day" },
  { value: "contact-attribute", label: "Contact attribute" },
  { value: "no-keyword-match", label: "No keyword rule replied" },
] as const

const MESSAGE_TYPES = ["text", "image", "video", "audio", "document", "sticker", "location", "interactive"]
const ATTR_OPERATORS = [
  { value: "=", label: "is" },
  { value: "!=", label: "is not" },
  { value: "contains", label: "contains" },
  { value: "does-not-contain", label: "doesn't contain" },
  { value: "exists", label: "is set" },
  { value: "does-not-exist", label: "is empty" },
]
const ATTRIBUTE_TRIGGERS = ["attribute-added", "attribute-changed"]

type Config = Record<string, unknown>
const str = (v: unknown) => (typeof v === "string" ? v : v == null ? "" : String(v))
const labelOf = (list: readonly { value: string; label: string }[], v: string) => list.find((x) => x.value === v)?.label ?? humanize(v)

function defaultConfig(action: string): Config {
  switch (action) {
    case "send-message":
      return { messageType: "text", text: "" }
    case "route-chat":
      return { assignee_id: "", team_id: "", override_existing_assignment: true }
    case "send-payment-request":
    case "send-creem-payment-request":
      return { amount: "", description: "", message: "", kind: "payment_link", expiry_minutes: 1440 }
    case "append-google-sheet":
      return { spreadsheet_id: "", sheet_name: "Sheet1", columns: [{ name: "Name", value: "{{name}}" }, { name: "Phone", value: "{{phone}}" }] }
    default:
      return {}
  }
}

function newCondition(type: string): RuleCondition {
  const id = `c-${uid().slice(0, 8)}`
  switch (type) {
    case "incoming-message":
      return { id, type, value: { keywords: [], matchingMethod: "contains" } }
    case "message-type":
      return { id, type, value: { types: ["text"] } }
    case "timestamp":
      return { id, type, value: { operator: "is-within", timePeriod: "working-hours" } }
    case "contact-attribute":
      return { id, type, value: { attribute: "", operator: "=", value: "" } }
    default:
      return { id, type, value: {} }
  }
}

/** Missing settings that would make the engine skip the action. Null when ready. */
function actionProblem(action: string, c: Config): string | null {
  switch (action) {
    case "send-message":
      return str(c.messageType || "text") === "text" ? (str(c.text).trim() ? null : "Write the message to send.") : c.media_material_id ? null : "Choose a media file to send."
    case "send-template-message":
      return c.message_template_id ? null : "Choose a template."
    case "start-chatbot":
      return c.flow_id ? null : "Choose a chatbot."
    case "route-chat":
      return c.assignee_id || c.team_id ? null : "Choose a teammate or a team."
    case "update-contact-attribute":
      return str(c.key).trim() ? null : "Choose the attribute to update."
    case "start-sequence":
      return c.sequence_id ? null : "Choose a sequence."
    case "send-notification":
      return c.notification_material_id ? null : "Choose who to notify."
    case "send-catalog":
      return c.catalog_id ? null : "Choose a library template."
    case "send-payment-request":
    case "send-creem-payment-request":
      return Number(c.amount) > 0 ? null : "Enter an amount above zero."
    case "append-google-sheet": {
      const cols = Array.isArray(c.columns) ? (c.columns as { name?: string }[]) : []
      if (!str(c.spreadsheet_id).trim()) return "Paste the spreadsheet link."
      if (!str(c.sheet_name).trim()) return "Enter the sheet (tab) name."
      return cols.some((x) => str(x.name).trim()) ? null : "Add at least one column."
    }
    default:
      return null
  }
}

function conditionSummary(c: RuleCondition): string {
  const v = (c.value ?? {}) as Record<string, unknown>
  switch (c.type) {
    case "incoming-message": {
      const kws = (Array.isArray(v.keywords) ? v.keywords : []) as string[]
      const list = kws.map((k) => `“${k}”`).join(translate(" or "))
      return kws.length ? (v.matchingMethod === "exact" ? translate("Message is {keywords}", { keywords: list }) : translate("Message contains {keywords}", { keywords: list })) : translate("Message keywords (none set)")
    }
    case "message-type":
      return translate("Message is {types}", { types: ((Array.isArray(v.types) ? v.types : []) as string[]).map((x) => translate(humanize(x))).join(translate(" or ")) || translate("any type") })
    case "contact-initiates-chat":
      return translate("Contact's first message")
    case "no-keyword-match":
      return translate("No keyword rule replied")
    case "timestamp": {
      if (str(v.timePeriod) === "specific-time") {
        if (v.operator === "is-after") return translate("After {time}", { time: str(v.time) })
        if (v.operator === "is-before") return translate("Before {time}", { time: str(v.time) })
        return v.operator === "is-not-within" ? translate("Outside {from}–{to}", { from: str(v.from), to: str(v.to) }) : translate("Between {from}–{to}", { from: str(v.from), to: str(v.to) })
      }
      return v.operator === "is-not-within" ? translate("Outside working hours") : translate("During working hours")
    }
    case "contact-attribute": {
      const op = translate(labelOf(ATTR_OPERATORS, str(v.operator) || "="))
      return ["exists", "does-not-exist"].includes(str(v.operator)) ? `${str(v.attribute)} ${op}` : `${str(v.attribute)} ${op} “${str(v.value)}”`
    }
    default:
      return humanize(c.type)
  }
}

function conditionsOf(fc?: RuleFilterConditions | null): RuleCondition[] {
  return Array.isArray(fc?.groups) ? fc.groups.flatMap((g) => (Array.isArray(g.conditions) ? g.conditions : [])) : []
}

/** The flat filter format the public API still accepts. */
function legacySummary(fc?: RuleFilterConditions | null): string | null {
  if (!fc || Array.isArray(fc.groups)) return null
  const match = str(fc.match)
  if (match === "keyword" || (!match && fc.keyword)) return translate("Message contains {keywords}", { keywords: `“${str(fc.keyword)}”` })
  if (match === "first_message") return translate("Contact's first message")
  if (match === "no_agent_reply") return translate("No agent has replied")
  if (match === "outside_hours") return translate("Outside working hours")
  if (match === "any") return translate("Any message")
  return null
}

// ─── Condition editor ───────────────────────────────────────────────────────

function ConditionEditor({
  c,
  onChange,
  onRemove,
  attributes,
}: {
  c: RuleCondition
  onChange: (c: RuleCondition) => void
  onRemove: () => void
  attributes: { id: string; name: string }[]
}) {
  const t = useT()
  const v = (c.value ?? {}) as Record<string, unknown>
  const set = (patch: Record<string, unknown>) => onChange({ ...c, value: { ...v, ...patch } })
  if (c.locked)
    return (
      <div className="flex items-center gap-2 rounded-lg bg-surface px-3 py-2 text-sm text-muted">
        <Lock className="size-3.5" /> {conditionSummary(c)}
      </div>
    )
  const types = (Array.isArray(v.types) ? v.types : []) as string[]
  return (
    <div className="space-y-2 rounded-lg bg-surface p-3 shadow-soft">
      <div className="flex items-center gap-2">
        <Select aria-label={t("Condition")} className="h-9" value={c.type} onChange={(e) => onChange(newCondition(e.target.value))}>
          {CONDITIONS.map((x) => (
            <option key={x.value} value={x.value}>
              {x.label}
            </option>
          ))}
        </Select>
        <Button variant="ghost" size="icon-sm" aria-label="Remove condition" onClick={onRemove}>
          <X />
        </Button>
      </div>
      {c.type === "incoming-message" && (
        <div className="grid grid-cols-1 gap-2 sm:grid-cols-[1fr_170px]">
          <ChipInput value={(Array.isArray(v.keywords) ? v.keywords : []) as string[]} onChange={(keywords) => set({ keywords })} placeholder={t("price, menu, hours")} />
          <Select aria-label={t("Matching")} value={str(v.matchingMethod) || "contains"} onChange={(e) => set({ matchingMethod: e.target.value })}>
            <option value="contains">Contains</option>
            <option value="exact">Exact match</option>
            <option value="fuzzy">Close match (typos)</option>
          </Select>
        </div>
      )}
      {c.type === "message-type" && (
        <div className="flex flex-wrap gap-1.5">
          {MESSAGE_TYPES.map((mt) => {
            const on = types.includes(mt)
            return (
              <button
                key={mt}
                type="button"
                aria-pressed={on}
                onClick={() => set({ types: on ? types.filter((x) => x !== mt) : [...types, mt] })}
                className={on ? "rounded-md bg-primary px-2 py-1 text-xs font-medium text-primary-fg" : "rounded-md bg-surface-2 px-2 py-1 text-xs font-medium text-muted"}
              >
                {t(humanize(mt))}
              </button>
            )
          })}
        </div>
      )}
      {c.type === "timestamp" && (
        <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
          <Select aria-label={t("Period")} className="h-9" value={str(v.timePeriod) || "working-hours"} onChange={(e) => set({ timePeriod: e.target.value, operator: "is-within" })}>
            <option value="working-hours">Working hours</option>
            <option value="specific-time">A specific time</option>
          </Select>
          <Select aria-label={t("Operator")} className="h-9" value={str(v.operator) || "is-within"} onChange={(e) => set({ operator: e.target.value })}>
            <option value="is-within">{v.timePeriod === "specific-time" ? "Between" : "During"}</option>
            <option value="is-not-within">Outside</option>
            {v.timePeriod === "specific-time" && <option value="is-after">After</option>}
            {v.timePeriod === "specific-time" && <option value="is-before">Before</option>}
          </Select>
          {v.timePeriod === "specific-time" &&
            (v.operator === "is-after" || v.operator === "is-before" ? (
              <Input type="time" aria-label="Time" className="h-9" value={str(v.time)} onChange={(e) => set({ time: e.target.value })} />
            ) : (
              <>
                <Input type="time" aria-label="From" className="h-9" value={str(v.from)} onChange={(e) => set({ from: e.target.value })} />
                <Input type="time" aria-label="To" className="h-9" value={str(v.to)} onChange={(e) => set({ to: e.target.value })} />
              </>
            ))}
          {v.timePeriod !== "specific-time" && (
            <p className="text-xs text-muted sm:col-span-2">
              {t("Uses your")}{" "}
              <Link className="text-primary underline" href="/settings/business-hours">
                {t("business hours")}
              </Link>
              .
            </p>
          )}
        </div>
      )}
      {c.type === "contact-attribute" && (
        <div className="grid grid-cols-1 gap-2 sm:grid-cols-3">
          <Select aria-label={t("Attribute")} className="h-9" value={str(v.attribute)} onChange={(e) => set({ attribute: e.target.value })}>
            <option value="">Choose an attribute</option>
            {attributes.map((a) => (
              <option key={a.id} value={a.name}>
                {a.name}
              </option>
            ))}
          </Select>
          <Select aria-label={t("Operator")} className="h-9" value={str(v.operator) || "="} onChange={(e) => set({ operator: e.target.value })}>
            {ATTR_OPERATORS.map((o) => (
              <option key={o.value} value={o.value}>
                {t(o.label)}
              </option>
            ))}
          </Select>
          {!["exists", "does-not-exist"].includes(str(v.operator)) && <Input aria-label="Value" className="h-9" value={str(v.value)} onChange={(e) => set({ value: e.target.value })} />}
        </div>
      )}
      {c.type === "no-keyword-match" && <p className="text-xs text-muted">{t("Runs only when no other keyword rule answered the message. Good for a fallback reply.")}</p>}
    </div>
  )
}

// ─── Action editor ──────────────────────────────────────────────────────────

const opts = (list?: { id: string; name?: string; title?: string }[]) =>
  (Array.isArray(list) ? list : []).map((o) => (
    <option key={o.id} value={o.id}>
      {o.name ?? o.title ?? o.id}
    </option>
  ))

function ActionEditor({ action, config, set, open, trigger }: { action: string; config: Config; set: (p: Config) => void; open: boolean; trigger: string }) {
  const t = useT()
  const on = (a: string) => open && a === action
  const mediaType = str(config.messageType) || "text"
  const templateId = str(config.message_template_id)
  const templates = useQuery({ queryKey: ["templates", "names"], queryFn: () => messageTemplatesApi.names(), enabled: on("send-template-message") })
  const template = useQuery({ queryKey: ["templates", templateId], queryFn: () => messageTemplatesApi.get(templateId), enabled: on("send-template-message") && !!templateId })
  const bots = useQuery({ queryKey: ["bot-flows", "all"], queryFn: () => botApi.list({ per_page: 100 }), enabled: on("start-chatbot") })
  const sequences = useQuery({ queryKey: ["sequence", "names"], queryFn: sequencesApi.names, enabled: on("start-sequence") })
  const users = useQuery({ queryKey: ["users", "names"], queryFn: usersApi.names, enabled: on("route-chat") })
  const teams = useQuery({ queryKey: ["teams", "names"], queryFn: teamsApi.names, enabled: on("route-chat") })
  const attrs = useQuery({ queryKey: ["attribute-keys", "names"], queryFn: attributeKeysApi.names, enabled: on("update-contact-attribute") })
  const notify = useQuery({ queryKey: ["notification-materials", "names"], queryFn: notificationMaterialsApi.names, enabled: on("send-notification") })
  const catalog = useQuery({ queryKey: ["template-catalog", "all"], queryFn: () => templateCatalogApi.list({ per_page: 100 }), enabled: on("send-catalog") })
  const media = useQuery({
    queryKey: ["media-materials", mediaType, "titles"],
    queryFn: () => mediaMaterialsApi.titles(mediaType as MediaType),
    enabled: on("send-message") && mediaType !== "text",
  })
  const google = useQuery({ queryKey: ["connectors", "google", "status"], queryFn: googleApi.status, enabled: on("append-google-sheet") })

  const vars = trigger === "payment-received" ? "{{name}}, {{phone}}, {{amount}}, {{currency}}, {{payment_id}}" : t("{{name}}, {{phone}} or a contact attribute")
  const placeholders = useMemo(() => {
    const body = template.data?.components?.find((c) => c.type === "BODY")?.text ?? ""
    return Array.from(new Set(Array.from(body.matchAll(/\{\{\s*([\w.]+)\s*\}\}/g)).map((m) => m[1])))
  }, [template.data])
  const tplVars = (config.template_variables ?? {}) as Record<string, string>
  const materialsLink = (
    <Link className="text-primary underline" href="/settings/materials">
      {t("materials")}
    </Link>
  )

  switch (action) {
    case "send-message":
      return (
        <div className="space-y-2">
          <Select aria-label={t("Message type")} value={mediaType} onChange={(e) => set({ messageType: e.target.value, media_material_id: null })}>
            <option value="text">Text</option>
            <option value="image">Image</option>
            <option value="video">Video</option>
            <option value="document">Document</option>
          </Select>
          {mediaType === "text" ? (
            <Field hint={t("Personalise with {vars}.", { vars })}>
              <Textarea aria-label={t("Message")} className="min-h-[80px]" value={str(config.text)} onChange={(e) => set({ text: e.target.value })} placeholder="Thanks for reaching out! We'll reply shortly." />
            </Field>
          ) : (
            <Field hint={<>{t("Files come from your")} {materialsLink}.</>}>
              <Select aria-label={t("Media")} value={str(config.media_material_id)} onChange={(e) => set({ media_material_id: e.target.value || null })}>
                <option value="">Choose a file</option>
                {opts(media.data)}
              </Select>
            </Field>
          )}
        </div>
      )
    case "send-template-message":
      return (
        <div className="space-y-2">
          <Select aria-label={t("Template")} value={templateId} onChange={(e) => set({ message_template_id: e.target.value, template_variables: {} })}>
            <option value="">Choose an approved template</option>
            {(templates.data ?? [])
              .filter((t) => (t as { status?: string }).status === undefined || (t as { status?: string }).status === "APPROVED")
              .map((t) => (
                <option key={t.id} value={t.id}>
                  {t.name} ({t.language})
                </option>
              ))}
          </Select>
          {placeholders.map((p) => (
            <Field key={p} label={t("Variable {placeholder}", { placeholder: `{{${p}}}` })} hint={t("Text or {vars}.", { vars })}>
              <Input value={tplVars[p] ?? ""} onChange={(e) => set({ template_variables: { ...tplVars, [p]: e.target.value } })} />
            </Field>
          ))}
        </div>
      )
    case "start-chatbot":
      return (
        <Select aria-label={t("Chatbot")} value={str(config.flow_id)} onChange={(e) => set({ flow_id: e.target.value })}>
          <option value="">Choose a chatbot</option>
          {opts(bots.data?.items.filter((b) => b.trigger_type !== "phone_call"))}
        </Select>
      )
    case "start-ai-agent":
      return (
        <div className="space-y-2">
          <AiBotSelect value={str(config.ai_chatbot_id)} onChange={(id) => set({ ai_chatbot_id: id })} />
          <p className="text-sm text-muted">{t("The AI agent replies from your knowledge base and hands the chat to your team when the customer asks for a person.")}</p>
        </div>
      )
    case "route-chat":
      return (
        <div className="space-y-2">
          <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
            <Select aria-label={t("Teammate")} value={str(config.assignee_id)} onChange={(e) => set({ assignee_id: e.target.value, team_id: e.target.value ? "" : config.team_id })}>
              <option value="">No specific teammate</option>
              {opts(users.data)}
            </Select>
            <Select aria-label={t("Team")} value={str(config.team_id)} onChange={(e) => set({ team_id: e.target.value, assignee_id: e.target.value ? "" : config.assignee_id })}>
              <option value="">No team</option>
              {opts(teams.data)}
            </Select>
          </div>
          <label className="flex items-center gap-2 text-sm">
            <Switch checked={config.override_existing_assignment !== false} onCheckedChange={(v) => set({ override_existing_assignment: v })} label={t("Reassign chats that are already assigned")} />
            {t("Reassign chats that are already assigned (stops a running chatbot)")}
          </label>
        </div>
      )
    case "update-contact-attribute":
      return (
        <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
          <Select aria-label={t("Attribute")} value={str(config.key)} onChange={(e) => set({ key: e.target.value })}>
            <option value="">Choose an attribute</option>
            {(Array.isArray(attrs.data) ? attrs.data : []).map((a) => (
              <option key={a} value={a}>
                {a}
              </option>
            ))}
          </Select>
          <Input aria-label={t("Value")} value={str(config.value)} onChange={(e) => set({ value: e.target.value })} placeholder="New value" />
        </div>
      )
    case "start-sequence":
      return (
        <Select aria-label={t("Sequence")} value={str(config.sequence_id)} onChange={(e) => set({ sequence_id: e.target.value })}>
          <option value="">Choose an active sequence</option>
          {opts(sequences.data)}
        </Select>
      )
    case "send-notification":
      return (
        <div className="space-y-2">
          <Field hint={<>{t("Recipient lists are notification")} {materialsLink}.</>}>
            <Select aria-label={t("Notify")} value={str(config.notification_material_id)} onChange={(e) => set({ notification_material_id: e.target.value })}>
              <option value="">Choose who to notify</option>
              {opts(notify.data)}
            </Select>
          </Field>
          <label className="flex items-center gap-2 text-sm">
            <Switch checked={config.only_if_unassigned === true} onCheckedChange={(v) => set({ only_if_unassigned: v })} label={t("Only while the chat is unassigned")} />
            {t("Only while the chat is unassigned")}
          </label>
        </div>
      )
    case "send-catalog":
      return (
        <Field hint="Sends the template's text as a normal message, inside the 24-hour window.">
          <Select aria-label={t("Library template")} value={str(config.catalog_id)} onChange={(e) => set({ catalog_id: e.target.value })}>
            <option value="">Choose a library template</option>
            {opts(catalog.data?.items)}
          </Select>
        </Field>
      )
    case "send-payment-request":
    case "send-creem-payment-request":
      return (
        <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
          <Field label="Amount" required>
            <Input type="number" min={1} step="0.01" value={str(config.amount)} onChange={(e) => set({ amount: e.target.value === "" ? "" : Number(e.target.value) })} />
          </Field>
          <Field label="Request type">
            <Select value={str(config.kind) || "payment_link"} onChange={(e) => set({ kind: e.target.value })}>
              <option value="payment_link">Payment link</option>
              <option value="qr_code">QR code</option>
            </Select>
          </Field>
          <Field label="Description" className="sm:col-span-2">
            <Input value={str(config.description)} onChange={(e) => set({ description: e.target.value })} placeholder="Consultation fee" />
          </Field>
          <Field label="Message" hint={t("Optional. Use {vars}.", { vars })} className="sm:col-span-2">
            <Textarea className="min-h-[64px]" value={str(config.message)} onChange={(e) => set({ message: e.target.value })} />
          </Field>
          <Field label="Expires after (minutes)">
            <Input type="number" min={2} value={str(config.expiry_minutes)} onChange={(e) => set({ expiry_minutes: e.target.value === "" ? "" : Number(e.target.value) })} />
          </Field>
        </div>
      )
    case "append-google-sheet": {
      const cols = (Array.isArray(config.columns) ? config.columns : []) as { name: string; value: string }[]
      const setCol = (i: number, p: Partial<{ name: string; value: string }>) => set({ columns: cols.map((c, j) => (j === i ? { ...c, ...p } : c)) })
      return (
        <div className="space-y-2">
          {google.data && !google.data.connected && (
            <p className="rounded-lg bg-warning-soft p-2.5 text-xs text-warning">
              {t("Google isn't connected yet.")}{" "}
              <Link className="font-medium underline" href="/connectors/integrations">
                {t("Connect Google")}
              </Link>{" "}
              {t("so rows can be added.")}
            </p>
          )}
          <Field label="Spreadsheet link or ID" required>
            <Input value={str(config.spreadsheet_id)} onChange={(e) => set({ spreadsheet_id: e.target.value })} placeholder="https://docs.google.com/spreadsheets/d/…" />
          </Field>
          <Field label="Sheet (tab) name" required>
            <Input value={str(config.sheet_name)} onChange={(e) => set({ sheet_name: e.target.value })} placeholder="Sheet1" />
          </Field>
          <Field label="Columns" hint={t("Values can use {vars}, {{message}} and {{date}}. Headers are written to an empty sheet.", { vars })}>
            <div className="space-y-1.5">
              {cols.map((c, i) => (
                <div key={i} className="flex gap-1.5">
                  <Input className="h-9" aria-label={t("Column {n} header", { n: i + 1 })} value={c.name} onChange={(e) => setCol(i, { name: e.target.value })} placeholder="Header" />
                  <Input className="h-9" aria-label={t("Column {n} value", { n: i + 1 })} value={c.value} onChange={(e) => setCol(i, { value: e.target.value })} placeholder="{{name}}" />
                  <Button variant="ghost" size="icon-sm" className="size-9" aria-label="Remove column" onClick={() => set({ columns: cols.filter((_, j) => j !== i) })}>
                    <X />
                  </Button>
                </div>
              ))}
              <Button variant="ghost" size="sm" onClick={() => set({ columns: [...cols, { name: "", value: "" }] })}>
                <Plus /> Add column
              </Button>
            </div>
          </Field>
        </div>
      )
    }
    default:
      return null
  }
}

// ─── Dialog ─────────────────────────────────────────────────────────────────

function RuleDialog({ open, rule, onClose }: { open: boolean; rule: Rule | null; onClose: () => void }) {
  const t = useT()
  const builtIn = !!rule?.built_in
  const [name, setName] = useState("")
  const [trigger, setTrigger] = useState("new-message")
  const [attributeKeyId, setAttributeKeyId] = useState("")
  const [conditions, setConditions] = useState<RuleCondition[]>([])
  const [action, setAction] = useState("send-message")
  const [config, setConfig] = useState<Config>(defaultConfig("send-message"))
  const [active, setActive] = useState(true)
  const attributeKeys = useQuery({ queryKey: ["attribute-keys", "list"], queryFn: () => attributeKeysApi.list({ per_page: 100 }), enabled: open })
  const attributes = useMemo(() => attributeKeys.data?.items ?? [], [attributeKeys.data])

  useEffect(() => {
    if (!open) return
    // Reset the draft whenever the dialog opens for a different rule.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setName(rule?.name ?? "")
    setTrigger(rule?.trigger_type ?? "new-message")
    setAttributeKeyId(rule?.attribute_key_id ?? "")
    setConditions(rule ? (rule.filter_conditions?.groups?.[0]?.conditions ?? []) : [newCondition("incoming-message")])
    setAction(rule?.action_type ?? "send-message")
    setConfig(rule?.action_config ? { ...rule.action_config } : defaultConfig("send-message"))
    setActive(rule?.is_active ?? true)
  }, [open, rule])

  const fc = rule?.filter_conditions ?? null
  const extraGroups = fc?.groups?.slice(1) ?? []
  const legacy = legacySummary(fc)
  const isMessage = trigger === "new-message"
  // Non-message triggers only evaluate contact-attribute conditions (RuleFilter::matchesNonMessageTrigger).
  const visible = conditions.map((c, i) => ({ c, i })).filter(({ c }) => isMessage || c.locked || c.type === "contact-attribute")
  const problem =
    actionProblem(action, config) ??
    (ATTRIBUTE_TRIGGERS.includes(trigger) && !attributeKeyId ? "Choose the attribute that triggers the rule." : null) ??
    (visible.some(({ c }) => c.type === "incoming-message" && !((c.value?.keywords as string[] | undefined) ?? []).length)
      ? "Add at least one keyword, or remove the keyword condition."
      : null) ??
    (visible.some(({ c }) => c.type === "contact-attribute" && !str(c.value?.attribute)) ? "Choose the attribute for each attribute condition." : null)

  const filter = (): RuleFilterConditions | null => {
    const kept = visible.map(({ c }) => c)
    if (legacy && !kept.length) return fc
    const groups = [...(kept.length ? [{ id: fc?.groups?.[0]?.id ?? "g1", conditions: kept }] : []), ...extraGroups]
    const base: RuleFilterConditions = fc && Array.isArray(fc.groups) ? { ...fc } : {}
    if (!groups.length) {
      delete base.groups
      delete base.totalConditions
      return Object.keys(base).length ? base : null
    }
    return { ...base, groups, totalConditions: groups.reduce((n, g) => n + g.conditions.length, 0) }
  }

  const save = useMutate(
    () => {
      if (builtIn) return rulesApi.update(rule!.id, { action_config: config, is_active: active })
      const body: RuleBody = {
        name: name.trim(),
        trigger_type: trigger,
        attribute_key_id: ATTRIBUTE_TRIGGERS.includes(trigger) ? attributeKeyId : null,
        filter_conditions: filter(),
        action_type: action,
        action_config: config,
        is_active: active,
      }
      return rule ? rulesApi.update(rule.id, body) : rulesApi.create(body)
    },
    { success: rule ? "Rule saved" : "Rule created", invalidate: [["rules"]], onSuccess: onClose },
  )

  const setCondition = (i: number, c: RuleCondition) => setConditions((cs) => cs.map((x, j) => (j === i ? c : x)))

  return (
    <Dialog
      open={open}
      onClose={onClose}
      size="lg"
      title={rule ? (builtIn ? t("Edit {name}", { name: rule.name }) : "Edit rule") : "New rule"}
      description={builtIn ? "A built-in rule: you can change its reply and turn it on or off." : "When something happens, OmniConnect does the rest."}
      footer={
        <>
          {problem && <p className="mr-auto self-center text-xs text-warning">{t(problem)}</p>}
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button loading={save.isPending} disabled={!name.trim() || !!problem} onClick={() => save.mutate(undefined)}>
            {rule ? "Save rule" : "Create rule"}
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-[1fr_auto] sm:items-end">
          <Field label="Rule name" required>
            <Input value={name} disabled={builtIn} onChange={(e) => setName(e.target.value)} placeholder="Reply to pricing questions" />
          </Field>
          <label className="flex h-10 items-center gap-2 text-sm">
            <Switch checked={active} onCheckedChange={setActive} label={t("Rule on")} /> {active ? t("On") : t("Off")}
          </label>
        </div>
        <div className="rounded-xl border border-primary/30 bg-primary-soft/30 p-4">
          <p className="mb-2 flex items-center gap-2 text-sm font-semibold text-primary-strong">
            <Zap className="size-4" /> <T>When</T>
          </p>
          <Select aria-label={t("Trigger")} value={trigger} disabled={builtIn} onChange={(e) => setTrigger(e.target.value)}>
            {TRIGGERS.map((t) => (
              <option key={t.value} value={t.value}>
                {t.label}
              </option>
            ))}
          </Select>
          {ATTRIBUTE_TRIGGERS.includes(trigger) && (
            <Field label="Attribute" className="mt-3" required>
              <Select value={attributeKeyId} disabled={builtIn} onChange={(e) => setAttributeKeyId(e.target.value)}>
                <option value="">Choose an attribute</option>
                {attributes.map((a) => (
                  <option key={a.id} value={a.id}>
                    {a.name}
                  </option>
                ))}
              </Select>
            </Field>
          )}
          {trigger === "customer-is-unresponsive" && <p className="mt-2 text-xs text-muted">{t("Runs once when the customer hasn't answered an agent's message for a while. A reply cancels it.")}</p>}
          {trigger === "payment-received" && <p className="mt-2 text-xs text-muted">{t("Runs when a Razorpay or Creem payment request is paid.")}</p>}
          {legacy && !visible.length && <p className="mt-3 rounded-lg bg-surface px-3 py-2 text-sm text-muted">{t("Only if: {condition}", { condition: legacy })}</p>}
          <div className="mt-3 space-y-2">
            {visible.length > 0 && <p className="text-xs font-medium text-muted">{t("Only if all of these are true")}</p>}
            <AnimatePresence initial={false}>
              {visible.map(({ c, i }) => (
                <motion.div key={c.id} layout initial={{ opacity: 0, y: -6 }} animate={{ opacity: 1, y: 0 }} exit={{ opacity: 0, x: 20 }}>
                  <ConditionEditor c={c} attributes={attributes} onChange={(n) => setCondition(i, { ...n, id: c.id })} onRemove={() => setConditions((cs) => cs.filter((_, j) => j !== i))} />
                </motion.div>
              ))}
            </AnimatePresence>
            {extraGroups.length > 0 && (
              <p className="text-xs text-muted">
                {extraGroups.length === 1
                  ? t("Or any of {count} more condition group (kept as they are).", { count: extraGroups.length })
                  : t("Or any of {count} more condition groups (kept as they are).", { count: extraGroups.length })}
              </p>
            )}
            {!builtIn && (
              <Button variant="ghost" size="sm" onClick={() => setConditions((cs) => [...cs, newCondition(isMessage ? "incoming-message" : "contact-attribute")])}>
                <Plus /> Add condition
              </Button>
            )}
          </div>
        </div>
        <div className="flex justify-center text-muted">
          <ArrowDown className="size-4" />
        </div>
        <div className="rounded-xl border border-accent/30 bg-accent-soft/30 p-4">
          <p className="mb-3 text-sm font-semibold text-accent">{t("Then")}</p>
          <div className="space-y-3">
            <Select
              aria-label={t("Action")}
              value={action}
              disabled={builtIn}
              onChange={(e) => {
                setAction(e.target.value)
                setConfig(defaultConfig(e.target.value))
              }}
            >
              {ACTIONS.map((x) => (
                <option key={x.value} value={x.value}>
                  {x.label}
                </option>
              ))}
            </Select>
            <ActionEditor action={action} config={config} set={(p) => setConfig((c) => ({ ...c, ...p }))} open={open} trigger={trigger} />
          </div>
        </div>
      </div>
    </Dialog>
  )
}

// ─── List ───────────────────────────────────────────────────────────────────

export function RulesView() {
  const t = useT()
  const [dialog, setDialog] = useState<{ open: boolean; rule: Rule | null }>({ open: false, rule: null })
  const close = useCallback(() => setDialog({ open: false, rule: null }), [])
  const toggle = useMutate((r: Rule) => rulesApi.toggle(r.id, !r.is_active), {
    invalidate: [["rules"]],
    success: (r) => (r?.is_active ? "Rule turned on" : "Rule turned off"),
  })
  const duplicate = useMutate((id: string) => rulesApi.duplicate(id), { success: "Rule duplicated", invalidate: [["rules"]] })
  const remove = useMutate((id: string) => rulesApi.remove(id), { success: "Rule deleted", invalidate: [["rules"]] })
  const templates = useQuery({ queryKey: ["templates", "names"], queryFn: () => messageTemplatesApi.names() })
  const bots = useQuery({ queryKey: ["bot-flows", "all"], queryFn: () => botApi.list({ per_page: 100 }) })
  const sequences = useQuery({ queryKey: ["sequence", "names"], queryFn: sequencesApi.names })
  const attributeKeys = useQuery({ queryKey: ["attribute-keys", "list"], queryFn: () => attributeKeysApi.list({ per_page: 100 }) })

  const names = useMemo(() => {
    const m = new Map<string, string>()
    for (const t of Array.isArray(templates.data) ? templates.data : []) m.set(t.id, t.name)
    for (const b of bots.data?.items ?? []) m.set(b.id, b.name)
    for (const s of Array.isArray(sequences.data) ? sequences.data : []) m.set(s.id, s.name)
    for (const a of attributeKeys.data?.items ?? []) m.set(a.id, a.name)
    return m
  }, [templates.data, bots.data, sequences.data, attributeKeys.data])

  const when = (r: Rule) => {
    const base = t(labelOf(TRIGGERS, r.trigger_type))
    const attr = r.attribute_key_id ? names.get(r.attribute_key_id) : null
    const detail = legacySummary(r.filter_conditions) ?? conditionsOf(r.filter_conditions).map(conditionSummary).join(" · ")
    return { base: attr ? `${base}: ${attr}` : base, detail }
  }
  const then = (r: Rule) => {
    const c = r.action_config ?? {}
    let detail = ""
    if (r.action_type === "send-message") detail = str(c.text) || (c.messageType && c.messageType !== "text" ? t(humanize(str(c.messageType))) : "")
    else if (r.action_type === "append-google-sheet") detail = str(c.sheet_name)
    else if (r.action_type === "send-payment-request" || r.action_type === "send-creem-payment-request") detail = c.amount ? t("Amount {amount}", { amount: str(c.amount) }) : ""
    else detail = names.get(str(c.message_template_id || c.flow_id || c.sequence_id)) ?? ""
    return { base: t(labelOf(ACTIONS, r.action_type)), detail }
  }

  return (
    <>
      <PageHeader
        title="Automations"
        description="Rules react to what customers do: greet, route, tag and follow up without anyone lifting a finger."
        actions={
          <Button onClick={() => setDialog({ open: true, rule: null })}>
            <Plus /> New rule
          </Button>
        }
      >
        <AutomationsNav />
      </PageHeader>
      <CrudSection<Rule>
        queryKey={["rules"]}
        api={{ list: rulesApi.list }}
        entity="Rule"
        onRowClick={(r) => setDialog({ open: true, rule: r })}
        rowActions={(r) => [
          { label: "Edit", icon: <Pencil />, onSelect: () => setDialog({ open: true, rule: r }) },
          { label: "Duplicate", icon: <Copy />, onSelect: () => duplicate.mutate(r.id) },
          {
            label: "Delete",
            icon: <Trash2 />,
            danger: true,
            hidden: !!r.built_in,
            onSelect: async () => {
              if (await confirm({ title: t("Delete {name}?", { name: r.name }), danger: true, confirmLabel: "Delete" })) remove.mutate(r.id)
            },
          },
        ]}
        empty={{ title: "No rules yet", description: "Start with a reply to pricing questions or a hand-over to your sales team." }}
        columns={[
          {
            key: "active",
            header: "On",
            className: "w-16",
            cell: (r) => (
              <span onClick={(e) => e.stopPropagation()}>
                <Switch
                  checked={r.is_active}
                  disabled={toggle.isPending}
                  onCheckedChange={() => {
                    const p = actionProblem(r.action_type, r.action_config ?? {})
                    if (!r.is_active && p) toast.error(t("Finish setting up “{name}” first: {problem}", { name: r.name, problem: t(p) }))
                    else toggle.mutate(r)
                  }}
                  label={r.is_active ? t("Turn {name} off", { name: r.name }) : t("Turn {name} on", { name: r.name })}
                />
              </span>
            ),
          },
          {
            key: "name",
            header: "Rule",
            cell: (r) => (
              <span className="flex flex-wrap items-center gap-1.5">
                <span className="font-medium">{r.name}</span>
                {r.built_in && <Badge tone="info">{t("Built-in")}</Badge>}
              </span>
            ),
          },
          {
            key: "trigger",
            header: "When",
            hideOnMobile: true,
            cell: (r) => {
              const w = when(r)
              return (
                <span className="block max-w-xs">
                  <span className="block">{w.base}</span>
                  {w.detail && <span className="block truncate text-xs text-muted">{w.detail}</span>}
                </span>
              )
            },
          },
          {
            key: "action",
            header: "Then",
            hideOnMobile: true,
            cell: (r) => {
              const th = then(r)
              return (
                <span className="block max-w-xs">
                  <Badge tone="accent">{th.base}</Badge>
                  {th.detail && <span className="mt-0.5 block truncate text-xs text-muted">{th.detail}</span>}
                </span>
              )
            },
          },
          { key: "execution_count", header: "Runs", hideOnMobile: true, cell: (r) => <span className="tabular-nums">{formatNumber(r.execution_count ?? 0)}</span> },
          { key: "last_executed_at", header: "Last run", hideOnMobile: true, cell: (r) => <span className="text-muted">{r.last_executed_at ? timeAgo(r.last_executed_at) : t("Never")}</span> },
        ]}
      />
      <RuleDialog open={dialog.open} rule={dialog.rule} onClose={close} />
    </>
  )
}
