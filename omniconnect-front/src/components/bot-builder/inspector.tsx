"use client"

import { useState, type ReactNode } from "react"
import Link from "next/link"
import { useQuery } from "@tanstack/react-query"
import { FileText, Plus, Trash2, Upload, X } from "lucide-react"
import { toast } from "sonner"
import { botApi, whatsappFlowsApi, type WebhookTestResult } from "@/api/automations.api"
import { messageTemplatesApi } from "@/api/templates.api"
import { attributeKeysApi, tagsApi } from "@/api/contacts.api"
import { usersApi, teamsApi } from "@/api/settings.api"
import { catalogApi } from "@/api/commerce.api"
import { googleApi } from "@/api/connectors.api"
import { AiBotSelect } from "@/components/ai/ai-bot-select"
import { Button } from "@/components/ui/button"
import { Field, Input, Select, Textarea } from "@/components/ui/input"
import { Switch } from "@/components/ui/switch"
import { ChipInput } from "@/components/shared/chip-input"
import { errorMessage, http } from "@/lib/http"
import { T, useT } from "@/lib/i18n"
import { pipelinesApi } from "@/api/crm.api"
import { CONDITION_OPERATORS, NODE_SPECS, TAG_OPERATORS, formatDelay, isVoiceKind, missingConfig, rows, strings, text, type Condition } from "@/components/bot-builder/node-types"
import { VoiceFields } from "@/components/bot-builder/voice-inspector"
import { spreadsheetIdOf, type FlowNode } from "@/components/bot-builder/graph"

type Data = Record<string, unknown>
type KV = { key: string; value: string }

const VARIABLE_HINT = "Use {{variable}} for saved answers and contact attributes, e.g. {{name}} or {{phone}}."

function ListEditor({ value, onChange, max, label, hint, maxLength }: { value: string[]; onChange: (v: string[]) => void; max: number; label: string; hint?: string; maxLength?: number }) {
  const t = useT()
  return (
    <Field label={label} hint={hint}>
      <div className="space-y-1.5">
        {value.map((v, i) => (
          <div key={i} className="flex gap-1.5">
            <Input className="h-9" maxLength={maxLength} value={v} onChange={(e) => onChange(value.map((x, j) => (j === i ? e.target.value : x)))} aria-label={`${t(label)} ${i + 1}`} />
            <Button variant="ghost" size="icon-sm" className="size-9" aria-label="Remove" onClick={() => onChange(value.filter((_, j) => j !== i))}>
              <X />
            </Button>
          </div>
        ))}
        {value.length < max && (
          <Button variant="ghost" size="sm" onClick={() => onChange([...value, ""])}>
            <Plus /> Add
          </Button>
        )}
      </div>
    </Field>
  )
}

/** Rows of two inputs (header/value, column/value, variable/path …). */
function PairsEditor<T extends Record<string, string>>({
  label,
  hint,
  value,
  onChange,
  keys,
  placeholders,
  blank,
}: {
  label: string
  hint?: ReactNode
  value: T[]
  onChange: (v: T[]) => void
  keys: [keyof T & string, keyof T & string]
  placeholders: [string, string]
  blank: T
}) {
  const t = useT()
  return (
    <Field label={label} hint={hint}>
      <div className="space-y-1.5">
        {value.map((row, i) => (
          <div key={i} className="grid grid-cols-[1fr_1fr_auto] gap-1.5">
            {keys.map((k, n) => (
              <Input
                key={k}
                className="h-9"
                aria-label={`${t(label)} ${i + 1} ${t(placeholders[n])}`}
                placeholder={placeholders[n]}
                value={row[k] ?? ""}
                onChange={(e) => onChange(value.map((x, j) => (j === i ? { ...x, [k]: e.target.value } : x)))}
              />
            ))}
            <Button variant="ghost" size="icon-sm" className="size-9" aria-label="Remove" onClick={() => onChange(value.filter((_, j) => j !== i))}>
              <X />
            </Button>
          </div>
        ))}
        <Button variant="ghost" size="sm" onClick={() => onChange([...value, { ...blank }])}>
          <Plus /> Add
        </Button>
      </div>
    </Field>
  )
}

function Toggle({ label, checked, onChange }: { label: string; checked: boolean; onChange: (v: boolean) => void }) {
  const t = useT()
  return (
    <label className="flex items-center justify-between gap-3 text-sm">
      {t(label)}
      <Switch checked={checked} onCheckedChange={onChange} label={t(label)} />
    </label>
  )
}

function asKv(v: unknown): KV[] {
  return rows<KV>(v).map((r) => ({ key: String(r.key ?? ""), value: String(r.value ?? "") }))
}

/** { "1": "x" } ⇄ [{ key: "1", value: "x" }] for template variables. */
function objToKv(v: unknown): KV[] {
  return v && typeof v === "object" && !Array.isArray(v) ? Object.entries(v as Record<string, unknown>).map(([key, value]) => ({ key, value: String(value ?? "") })) : []
}
function kvToObj(list: KV[]): Record<string, string> {
  return Object.fromEntries(list.map((r) => [r.key, r.value]))
}

/** Products in the connected Meta catalog (ids the product step sends). */
async function catalogProducts() {
  const r = await http.get<{ data?: { id: string; name: string }[] }>("/settings/whatsapp-business-account/catalog/products", { limit: 100 })
  return Array.isArray(r?.data) ? r.data : []
}

const DELAY_UNITS = [
  { value: 1, label: "seconds" },
  { value: 60, label: "minutes" },
  { value: 3600, label: "hours" },
]

export function Inspector({
  flowId,
  node,
  variables,
  startsWith,
  onEditStart,
  onChange,
  onDelete,
}: {
  flowId: string
  node: FlowNode
  /** Answers saved by other steps, offered in variable pickers. */
  variables: string[]
  /** What starts the chatbot, shown on the Start step. */
  startsWith: string
  onEditStart: () => void
  onChange: (data: Data) => void
  onDelete: () => void
}) {
  const t = useT()
  const d = node.data
  const set = (patch: Data) => onChange({ ...d, ...patch })
  const kind = node.type
  const spec = NODE_SPECS[kind]
  const is = (...kinds: string[]) => kinds.includes(kind)

  const templates = useQuery({ queryKey: ["templates", "names"], queryFn: messageTemplatesApi.names, enabled: is("template", "notify_number") })
  const attrs = useQuery({ queryKey: ["attribute-keys", "names"], queryFn: attributeKeysApi.names, enabled: is("condition", "update_attribute", "question") })
  const tags = useQuery({ queryKey: ["tags", "names"], queryFn: tagsApi.names, enabled: is("set_tags", "condition") })
  const pipelines = useQuery({ queryKey: ["pipelines"], queryFn: pipelinesApi.list, enabled: is("create_deal") })
  const users = useQuery({ queryKey: ["users", "names"], queryFn: usersApi.names, enabled: is("assign_user") })
  const teams = useQuery({ queryKey: ["teams", "names"], queryFn: teamsApi.names, enabled: is("assign_team") })
  const flows = useQuery({ queryKey: ["bot-flows", "all"], queryFn: () => botApi.list({ per_page: 100 }), enabled: is("trigger_chatbot") })
  const waFlows = useQuery({ queryKey: ["whatsapp-flows", "published"], queryFn: whatsappFlowsApi.published, enabled: is("whatsapp_flow") })
  const sets = useQuery({ queryKey: ["catalog", "sets"], queryFn: catalogApi.sets, enabled: is("catalog"), retry: false })
  const products = useQuery({ queryKey: ["catalog", "products", "picker"], queryFn: catalogProducts, enabled: is("product"), retry: false })
  const google = useQuery({ queryKey: ["connectors", "google", "status"], queryFn: googleApi.status, enabled: is("google_sheet"), retry: false })
  const [testing, setTesting] = useState(false)
  const [testResult, setTestResult] = useState<WebhookTestResult | null>(null)
  const [uploading, setUploading] = useState(false)

  const varOptions = Array.from(new Set([...variables, ...(Array.isArray(attrs.data) ? attrs.data : []), "name", "phone"])).filter(Boolean)
  const missing = kind === "start" ? null : missingConfig(kind, d)

  const testWebhook = async () => {
    setTesting(true)
    setTestResult(null)
    try {
      const method = text(d.webhook_method) || "POST"
      const r = await botApi.testWebhook({
        url: text(d.webhook_url),
        method,
        headers: asKv(d.webhook_headers).filter((h) => h.key.trim()),
        query_params: asKv(d.webhook_query_params).filter((h) => h.key.trim()),
        body_type: ["GET", "DELETE"].includes(method) ? "none" : text(d.webhook_body_type) || "raw",
        body_template: text(d.webhook_body_template) || null,
        body_content_type: text(d.webhook_body_content_type) || null,
        response_variables: rows<{ variableName: string; responsePath: string; targetType?: string }>(d.webhook_response_variables).filter((r) => text(r.variableName)),
      })
      setTestResult(r)
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setTesting(false)
    }
  }

  const upload = async (file: File) => {
    setUploading(true)
    try {
      const r = await botApi.uploadMedia(flowId, file)
      set({ media_items: [...rows(d.media_items), { bot_media_id: r.id, sys_filename: r.sys_filename, filename: r.filename, media_type: r.media_type, url: r.url }] })
    } catch (err) {
      toast.error(errorMessage(err))
    } finally {
      setUploading(false)
    }
  }

  const templateSelect = (field: string, label: string, emptyLabel = "Choose a template") => (
    <Field label={label}>
      <Select value={text(d[field])} onChange={(e) => set({ [field]: e.target.value })}>
        <option value="">{emptyLabel}</option>
        {(templates.data ?? []).map((t) => (
          <option key={t.id} value={t.id}>
            {t.name} ({t.language})
          </option>
        ))}
      </Select>
    </Field>
  )

  const conditions = rows<Condition>(d.conditions)
  const setCondition = (i: number, p: Partial<Condition>) => set({ conditions: conditions.map((c, j) => (j === i ? { ...c, ...p } : c)) })
  const delay = Number(d.delay_seconds ?? 0)
  const delayUnit = [...DELAY_UNITS].reverse().find((u) => delay >= u.value && delay % u.value === 0)?.value ?? 1
  const waitMinutes = Number(d.wait_minutes ?? 60)
  const waitUnit = waitMinutes >= 60 && waitMinutes % 60 === 0 ? 60 : 1
  const isPayment = is("collect_payment", "collect_payment_creem")

  return (
    <div className="space-y-4 p-4">
      <div>
        <p className="font-display text-lg font-semibold">{t(spec.label)}</p>
        <p className="text-[13px] text-muted">{t(spec.description)}</p>
        {missing && <p className="mt-2 rounded-lg bg-warning/10 px-3 py-2 text-xs text-warning">{t("This step needs {what} before the chatbot can go live.", { what: missing })}</p>}
      </div>

      <datalist id="bot-variables">
        {varOptions.map((v) => (
          <option key={v} value={v} />
        ))}
      </datalist>

      {kind !== "start" && kind !== "catalog" && (
        <Field label="Step name" hint="Shown on the canvas only.">
          <Input maxLength={255} value={text(d.label)} onChange={(e) => set({ label: e.target.value })} placeholder={spec.label} />
        </Field>
      )}

      {isVoiceKind(kind) && <VoiceFields flowId={flowId} kind={kind} data={d} onChange={set} />}

      {kind === "start" && (
        <>
          <div className="rounded-xl border border-border bg-surface-2 p-3 text-sm">
            <p className="text-xs text-muted">{t("Starts with")}</p>
            <p className="font-medium">{startsWith}</p>
          </div>
          <Button variant="outline" size="sm" onClick={onEditStart}>
            Change what starts it
          </Button>
          <p className="text-sm text-muted">{t("Connect the first step to Start.")}</p>
        </>
      )}

      {is("message", "question", "whatsapp_flow", "catalog", "collect_payment", "collect_payment_creem") && (
        <Field label={is("question") ? "Question" : isPayment ? "Message with the payment link" : "Message"} hint={VARIABLE_HINT}>
          <Textarea aria-label={t(is("question") ? "Question text" : "Message text")} value={String(d.content_text ?? "")} onChange={(e) => set({ content_text: e.target.value })} className="min-h-[110px]" maxLength={4096} />
        </Field>
      )}

      {kind === "message" && (
        <>
          <ListEditor
            label="Reply buttons"
            hint="Up to 3, 20 characters each. Each button gets its own path on the canvas."
            max={3}
            maxLength={20}
            value={strings(d.buttons)}
            onChange={(buttons) => set({ buttons })}
          />
          <Field label="Media" hint="Images, videos and documents up to 15 MB.">
            <div className="space-y-1.5">
              {rows<{ filename?: string; media_type?: string; sys_filename?: string }>(d.media_items).map((m, i) => (
                <div key={m.sys_filename ?? i} className="flex items-center gap-2 rounded-lg border border-border px-2 py-1.5 text-sm">
                  <FileText className="size-4 shrink-0 text-muted" />
                  <span className="min-w-0 flex-1 truncate">{m.filename ?? m.sys_filename}</span>
                  <span className="text-xs text-muted">{m.media_type}</span>
                  <Button variant="ghost" size="icon-sm" aria-label="Remove media" onClick={() => set({ media_items: rows(d.media_items).filter((_, j) => j !== i) })}>
                    <X />
                  </Button>
                </div>
              ))}
              <label className="inline-flex h-9 cursor-pointer items-center gap-2 rounded-[10px] border border-border px-3 text-sm hover:bg-surface-2">
                <Upload className="size-4" /> {t(uploading ? "Uploading…" : "Upload a file")}
                <input
                  type="file"
                  hidden
                  disabled={uploading}
                  accept="image/jpeg,image/png,image/webp,image/gif,video/mp4,video/3gpp,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.csv"
                  onChange={(e) => {
                    const f = e.target.files?.[0]
                    e.target.value = ""
                    if (f) void upload(f)
                  }}
                />
              </label>
            </div>
          </Field>
          {rows(d.media_items).length > 0 && !strings(d.buttons).some((b) => b.trim()) && (
            <Toggle label="Send the text as the media caption" checked={d.media_with_caption !== false} onChange={(v) => set({ media_with_caption: v })} />
          )}
        </>
      )}

      {kind === "question" && (
        <>
          <Field label="Expect">
            <Select value={text(d.input_type) || "text"} onChange={(e) => set({ input_type: e.target.value, choice_source: e.target.value === "choice" ? "manual" : e.target.value === "date" ? "date" : null })}>
              <option value="text">Any text</option>
              <option value="number">A number</option>
              <option value="phone">A phone number</option>
              <option value="email">An email address</option>
              <option value="date">A date (offers the next days)</option>
              <option value="choice">One of a list of choices</option>
            </Select>
          </Field>
          {text(d.input_type) === "choice" && (
            <ListEditor
              label="Choices"
              hint="Up to 10. Each choice gets its own path on the canvas."
              max={10}
              maxLength={24}
              value={strings(d.choices)}
              onChange={(choices) => set({ choices })}
            />
          )}
          {text(d.input_type) === "date" && (
            <Field label="Days to offer">
              <Input type="number" min={1} max={30} value={Number(d.days_ahead ?? 7)} onChange={(e) => set({ days_ahead: Math.min(30, Math.max(1, Number(e.target.value) || 1)) })} />
            </Field>
          )}
          <Field label="Save the answer as" hint="A variable name, e.g. email. It's also saved on the contact as an attribute.">
            <Input list="bot-variables" value={text(d.save_variable)} onChange={(e) => set({ save_variable: e.target.value.replace(/\s+/g, "_") })} placeholder="email" />
          </Field>
        </>
      )}

      {kind === "condition" && (
        <Field label="Rules" hint="Checked top to bottom; the first match wins. Anything else follows Else.">
          <div className="space-y-2">
            {conditions.map((c, i) => (
              <div key={i} className="space-y-1.5 rounded-lg border border-border p-2">
                <div className="flex items-center justify-between text-xs font-medium text-muted">
                  {t(i === 0 ? "If" : "Else if")}
                  <Button variant="ghost" size="icon-sm" aria-label="Remove rule" onClick={() => set({ conditions: conditions.filter((_, j) => j !== i) })}>
                    <X />
                  </Button>
                </div>
                <Select
                  className="h-9"
                  aria-label={t("Check")}
                  value={c.source === "tag" ? "tag" : "variable"}
                  onChange={(e) => setCondition(i, e.target.value === "tag" ? { source: "tag", variable: "", operator: "has", value: "" } : { source: undefined, operator: "equals", value: "" })}
                >
                  <option value="variable">An answer or attribute</option>
                  <option value="tag">A tag on the contact or chat</option>
                </Select>
                {c.source !== "tag" && (
                  <Input list="bot-variables" className="h-9" aria-label="Variable" placeholder="Variable, e.g. department" value={c.variable ?? ""} onChange={(e) => setCondition(i, { variable: e.target.value })} />
                )}
                <div className="grid grid-cols-2 gap-1.5">
                  <Select className="h-9" aria-label={t("Operator")} value={c.operator || "equals"} onChange={(e) => setCondition(i, { operator: e.target.value })}>
                    {Object.entries(c.source === "tag" ? TAG_OPERATORS : CONDITION_OPERATORS).map(([v, l]) => (
                      <option key={v} value={v}>
                        {l}
                      </option>
                    ))}
                  </Select>
                  <Input className="h-9" aria-label="Value" list={c.source === "tag" ? "bot-tags" : undefined} placeholder={c.source === "tag" ? "vip" : "Value"} value={String(c.value ?? "")} onChange={(e) => setCondition(i, { value: e.target.value })} />
                </div>
              </div>
            ))}
            <Button variant="ghost" size="sm" onClick={() => set({ conditions: [...conditions, { variable: "", operator: "equals", value: "" }] })}>
              <Plus /> Add rule
            </Button>
            <datalist id="bot-tags">
              {(Array.isArray(tags.data) ? tags.data : []).map((t) => (
                <option key={t} value={t} />
              ))}
            </datalist>
          </div>
        </Field>
      )}

      {kind === "wait_reply" && (
        <>
          <Field label="Wait at most" hint="Up to 24 hours. After that the chatbot follows “No reply in time”.">
            <div className="grid grid-cols-2 gap-2">
              <Input
                type="number"
                min={1}
                aria-label="Waiting time"
                value={Math.round(waitMinutes / waitUnit)}
                onChange={(e) => set({ wait_minutes: Math.min(1440, Math.max(0, Math.round(Number(e.target.value) || 0) * waitUnit)) })}
              />
              <Select aria-label={t("Unit")} value={waitUnit} onChange={(e) => set({ wait_minutes: Math.min(1440, Math.max(1, Math.round(waitMinutes / waitUnit)) * Number(e.target.value)) })}>
                <option value={1}>minutes</option>
                <option value={60}>hours</option>
              </Select>
            </div>
          </Field>
          <Field label="Save the reply as" hint="Optional variable name.">
            <Input list="bot-variables" value={text(d.save_variable)} onChange={(e) => set({ save_variable: e.target.value.replace(/\s+/g, "_") })} placeholder="feedback" />
          </Field>
        </>
      )}

      {kind === "end_session" && (
        <Field label="Closing message" hint={`${t("Optional.")} ${t(VARIABLE_HINT)}`}>
          <Textarea aria-label={t("Closing message")} value={String(d.content_text ?? "")} onChange={(e) => set({ content_text: e.target.value })} maxLength={4096} placeholder="Thank you, {{name}}. Have a good day!" />
        </Field>
      )}

      {kind === "search_product" && (
        <>
          <Field label="Search for">
            <Select aria-label={t("Search for")} value={text(d.search_source) || "message"} onChange={(e) => set({ search_source: e.target.value })}>
              <option value="message">The customer&apos;s last message</option>
              <option value="variable">A saved answer</option>
            </Select>
          </Field>
          {text(d.search_source) === "variable" && (
            <Field label="Answer">
              <Input list="bot-variables" value={text(d.search_variable)} onChange={(e) => set({ search_variable: e.target.value })} placeholder="product_name" />
            </Field>
          )}
          <Field label="Show at most">
            <Input aria-label="Show at most" type="number" min={1} max={10} value={Number(d.search_limit ?? 5)} onChange={(e) => set({ search_limit: Math.min(10, Math.max(1, Number(e.target.value) || 1)) })} />
          </Field>
          <Field label="Text above the products" hint={VARIABLE_HINT}>
            <Textarea value={String(d.content_text ?? "")} onChange={(e) => set({ content_text: e.target.value })} className="min-h-[70px]" maxLength={1000} />
          </Field>
          <Field label="Save the found names as" hint="Optional variable name.">
            <Input value={text(d.save_variable)} onChange={(e) => set({ save_variable: e.target.value.replace(/\s+/g, "_") })} placeholder="products_found" />
          </Field>
          <p className="text-xs text-muted">{t("Searches the products on your Products page. They are sent as product cards when all of them are in your WhatsApp catalog, otherwise as a list.")}</p>
        </>
      )}

      {kind === "create_deal" && (
        <>
          <Field label="Pipeline">
            <Select aria-label={t("Pipeline")} value={text(d.deal_pipeline_id)} onChange={(e) => set({ deal_pipeline_id: e.target.value, deal_stage_id: "" })}>
              <option value="">Your default pipeline</option>
              {(pipelines.data ?? []).map((p) => (
                <option key={p.id} value={p.id}>
                  {p.name}
                </option>
              ))}
            </Select>
          </Field>
          <Field label="Stage">
            <Select aria-label={t("Stage")} value={text(d.deal_stage_id)} onChange={(e) => set({ deal_stage_id: e.target.value })}>
              <option value="">The first stage</option>
              {(pipelines.data?.find((p) => (text(d.deal_pipeline_id) ? p.id === d.deal_pipeline_id : p.is_default))?.stages ?? []).map((s) => (
                <option key={s.id} value={s.id}>
                  {s.name}
                </option>
              ))}
            </Select>
          </Field>
          <Field label="Deal name" hint={VARIABLE_HINT}>
            <Input aria-label="Deal name" maxLength={255} value={String(d.deal_title ?? "")} onChange={(e) => set({ deal_title: e.target.value })} placeholder="Wedding order, {{name}}" />
          </Field>
          <Field label="Value" hint="A number, or a saved answer such as {{budget}}.">
            <Input aria-label="Value" maxLength={255} value={String(d.deal_value ?? "")} onChange={(e) => set({ deal_value: e.target.value })} placeholder="0" />
          </Field>
        </>
      )}

      {kind === "time_delay" && (
        <Field label="Wait" hint={t("Up to 3 hours. Currently {time}.", { time: formatDelay(delay) })}>
          <div className="grid grid-cols-2 gap-2">
            <Input
              type="number"
              min={1}
              aria-label="Delay"
              value={Math.round(delay / delayUnit)}
              onChange={(e) => set({ delay_seconds: Math.min(10800, Math.max(0, Math.round(Number(e.target.value) || 0) * delayUnit)) })}
            />
            <Select aria-label={t("Unit")} value={delayUnit} onChange={(e) => set({ delay_seconds: Math.min(10800, Math.max(1, Math.round(delay / delayUnit)) * Number(e.target.value)) })}>
              {DELAY_UNITS.map((u) => (
                <option key={u.value} value={u.value}>
                  {u.label}
                </option>
              ))}
            </Select>
          </div>
        </Field>
      )}

      {kind === "template" && (
        <>
          {templateSelect("template_id", "Template")}
          <PairsEditor<KV>
            label="Template variables"
            hint={`${t("For a template with placeholders: the number (1, 2, …) and what to fill in.")} ${t(VARIABLE_HINT)}`}
            value={objToKv(d.notify_template_variables)}
            onChange={(v) => set({ notify_template_variables: kvToObj(v) })}
            keys={["key", "value"]}
            placeholders={["1", "{{name}}"]}
            blank={{ key: "", value: "" }}
          />
        </>
      )}

      {kind === "trigger_chatbot" && (
        <Field label="Chatbot to start" hint="This chatbot ends and the chosen one starts from its first step.">
          <Select value={text(d.trigger_flow_id)} onChange={(e) => set({ trigger_flow_id: e.target.value })}>
            <option value="">Choose a chatbot</option>
            {(flows.data?.items ?? [])
              .filter((f) => f.id !== flowId && f.trigger_type !== "phone_call")
              .map((f) => (
                <option key={f.id} value={f.id}>
                  {f.name}
                </option>
              ))}
          </Select>
        </Field>
      )}

      {kind === "assign_user" && (
        <Field label="Assign to">
          <Select value={text(d.assigned_user_id)} onChange={(e) => set({ assigned_user_id: e.target.value })}>
            <option value="">Choose an agent</option>
            <option value="bot">Unassign (keep the bot in charge)</option>
            {(users.data ?? []).map((u) => (
              <option key={u.id} value={u.id}>
                {u.name}
              </option>
            ))}
          </Select>
        </Field>
      )}

      {kind === "assign_team" && (
        <>
          <Field label="Team">
            <Select value={strings(d.team_ids)[0] ?? ""} onChange={(e) => set({ team_ids: e.target.value ? [e.target.value] : [] })}>
              <option value="">Choose a team</option>
              {(teams.data ?? []).map((t) => (
                <option key={t.id} value={t.id}>
                  {t.name}
                </option>
              ))}
            </Select>
          </Field>
          <Field label="Within the team">
            <Select value={text(d.assignment_type) || "round_robin"} onChange={(e) => set({ assignment_type: e.target.value })}>
              <option value="round_robin">Assign the least busy member (round robin)</option>
              <option value="direct">Leave it with the team</option>
            </Select>
          </Field>
        </>
      )}

      {kind === "update_chat_status" && (
        <Field label="Set the chat to">
          <Select value={text(d.chat_status)} onChange={(e) => set({ chat_status: e.target.value })}>
            <option value="open">Open</option>
            <option value="pending">Pending</option>
            <option value="solved">Solved</option>
          </Select>
        </Field>
      )}

      {kind === "set_tags" && (
        <Field label="Tags" hint="New tags are created automatically.">
          <ChipInput value={strings(d.tags)} onChange={(v) => set({ tags: v })} suggestions={Array.isArray(tags.data) ? tags.data : []} placeholder={t("lead, vip")} />
        </Field>
      )}

      {kind === "update_attribute" && (
        <Field label="Updates" hint={VARIABLE_HINT}>
          <div className="space-y-2">
            {rows<{ type: string; attribute: string; value: string }>(d.attribute_updates).map((u, i, all) => {
              const patch = (p: Partial<typeof u>) => set({ attribute_updates: all.map((x, j) => (j === i ? { ...x, ...p } : x)) })
              return (
                <div key={i} className="space-y-1.5 rounded-lg border border-border p-2">
                  <div className="flex gap-1.5">
                    <Select className="h-9" aria-label={t("Save to")} value={u.type === "variable" ? "variable" : "custom_attribute"} onChange={(e) => patch({ type: e.target.value })}>
                      <option value="custom_attribute">Contact attribute</option>
                      <option value="variable">Flow variable</option>
                    </Select>
                    <Button variant="ghost" size="icon-sm" className="size-9" aria-label="Remove" onClick={() => set({ attribute_updates: all.filter((_, j) => j !== i) })}>
                      <X />
                    </Button>
                  </div>
                  <Input list="bot-variables" className="h-9" aria-label="Name" placeholder="Name, e.g. city" value={u.attribute ?? ""} onChange={(e) => patch({ attribute: e.target.value })} />
                  <Input className="h-9" aria-label="Value" placeholder="Value, e.g. {{city}}" value={u.value ?? ""} onChange={(e) => patch({ value: e.target.value })} />
                </div>
              )
            })}
            <Button variant="ghost" size="sm" onClick={() => set({ attribute_updates: [...rows(d.attribute_updates), { type: "custom_attribute", attribute: "", value: "" }] })}>
              <Plus /> Add update
            </Button>
          </div>
        </Field>
      )}

      {kind === "whatsapp_flow" && (
        <>
          <Field label="WhatsApp Flow" hint="Only published Flows can be sent. The answers are saved as variables.">
            <Select value={text(d.whatsapp_flow_id)} onChange={(e) => set({ whatsapp_flow_id: e.target.value })}>
              <option value="">Choose a published Flow</option>
              {(Array.isArray(waFlows.data) ? waFlows.data : []).map((f) => (
                <option key={f.id} value={f.id}>
                  {f.name}
                </option>
              ))}
            </Select>
          </Field>
          <div className="grid grid-cols-2 gap-2">
            <Field label="Header">
              <Input maxLength={60} value={text(d.header_text)} onChange={(e) => set({ header_text: e.target.value })} />
            </Field>
            <Field label="Footer">
              <Input maxLength={60} value={text(d.footer_text)} onChange={(e) => set({ footer_text: e.target.value })} />
            </Field>
          </div>
          <Field label="Button label">
            <Input maxLength={20} value={text(d.button_text)} onChange={(e) => set({ button_text: e.target.value })} placeholder="Open" />
          </Field>
          <Toggle label="Send a fallback message if the Flow can't be sent" checked={!!d.fallback_enabled} onChange={(v) => set({ fallback_enabled: v })} />
          {!!d.fallback_enabled && (
            <Field label="Fallback message">
              <Textarea value={String(d.fallback_message ?? "")} onChange={(e) => set({ fallback_message: e.target.value })} />
            </Field>
          )}
        </>
      )}

      {kind === "catalog" && (
        <>
          <Field label="Header">
            <Input maxLength={60} value={text(d.label)} onChange={(e) => set({ label: e.target.value })} placeholder="Our bestsellers" />
          </Field>
          <Field label="Product set" hint={sets.error ? "Connect a catalog in Commerce settings to pick a set." : undefined}>
            <Select value={strings(d.catalog_set_ids)[0] ?? ""} onChange={(e) => set({ catalog_set_ids: e.target.value ? [e.target.value] : [] })}>
              <option value="">Choose a product set</option>
              {(Array.isArray(sets.data) ? sets.data : []).map((s) => (
                <option key={s.id} value={s.id}>
                  {s.name}
                </option>
              ))}
            </Select>
          </Field>
        </>
      )}

      {kind === "product" && (
        <Field label="Products" hint={products.error ? "Connect a catalog in Commerce settings to pick products." : "Up to 30 products from your WhatsApp catalog."}>
          <div className="max-h-64 space-y-1 overflow-y-auto rounded-lg border border-border p-2">
            {(products.data ?? []).length === 0 && <p className="text-xs text-muted">{t(products.isLoading ? "Loading products…" : "No catalog products found.")}</p>}
            {(products.data ?? []).map((p) => {
              const ids = strings(d.product_ids)
              const on = ids.includes(String(p.id))
              return (
                <label key={p.id} className="flex items-center gap-2 text-sm">
                  <input
                    type="checkbox"
                    checked={on}
                    onChange={() => set({ product_ids: on ? ids.filter((x) => x !== String(p.id)) : [...ids, String(p.id)].slice(0, 30) })}
                  />
                  <span className="truncate">{p.name}</span>
                </label>
              )
            })}
          </div>
        </Field>
      )}

      {kind === "notify_number" && (
        <>
          <Field label="WhatsApp number to alert">
            <div className="grid grid-cols-[80px_1fr] gap-2">
              <Input aria-label="Country code" value={text(d.notify_country_code)} onChange={(e) => set({ notify_country_code: e.target.value.replace(/\D/g, "") })} placeholder="91" />
              <Input aria-label="Phone" value={text(d.notify_phone)} onChange={(e) => set({ notify_phone: e.target.value.replace(/[^\d]/g, "") })} placeholder="9876543210" />
            </div>
          </Field>
          <Field label="Send">
            <Select value={text(d.notify_message_type) || "custom_text"} onChange={(e) => set({ notify_message_type: e.target.value })}>
              <option value="custom_text">A text message</option>
              <option value="template">A template</option>
            </Select>
          </Field>
          {text(d.notify_message_type) === "template" ? (
            <>
              {templateSelect("notify_template_id", "Template")}
              <PairsEditor<KV>
                label="Template variables"
                hint="Placeholder number (1, 2, …) and its value."
                value={objToKv(d.notify_template_variables)}
                onChange={(v) => set({ notify_template_variables: kvToObj(v) })}
                keys={["key", "value"]}
                placeholders={["1", "{{name}}"]}
                blank={{ key: "", value: "" }}
              />
            </>
          ) : (
            <>
              <Field label="Alert text" hint={VARIABLE_HINT}>
                <Textarea value={String(d.content_text ?? "")} onChange={(e) => set({ content_text: e.target.value })} placeholder="New lead {{name}} ({{phone}}) wants a call back." />
              </Field>
              {templateSelect("notify_fallback_template_id", "Fallback template", "No fallback")}
              <p className="-mt-2 text-xs text-muted">{t("Text only reaches a number that messaged you in the last 24 hours; the fallback template is sent otherwise.")}</p>
            </>
          )}
        </>
      )}

      {isPayment && (
        <>
          <Field label="Amount">
            <Select value={text(d.payment_amount_mode) || "fixed"} onChange={(e) => set({ payment_amount_mode: e.target.value })}>
              <option value="fixed">A fixed amount</option>
              <option value="variable">From a saved answer</option>
            </Select>
          </Field>
          {text(d.payment_amount_mode) === "variable" ? (
            <Input list="bot-variables" aria-label="Amount variable" value={text(d.payment_amount_variable)} onChange={(e) => set({ payment_amount_variable: e.target.value })} placeholder="{{amount}}" />
          ) : (
            <Input type="number" min={1} step="0.01" aria-label="Amount" value={d.payment_amount === null || d.payment_amount === undefined ? "" : String(d.payment_amount)} onChange={(e) => set({ payment_amount: e.target.value === "" ? null : Number(e.target.value) })} placeholder="499" />
          )}
          {kind === "collect_payment" && (
            <Field label="Send as">
              <Select value={text(d.payment_kind) || "payment_link"} onChange={(e) => set({ payment_kind: e.target.value })}>
                <option value="payment_link">Payment link</option>
                <option value="qr_code">UPI QR code</option>
              </Select>
            </Field>
          )}
          <Field label="Description" hint="Shown on the payment page.">
            <Input maxLength={2048} value={text(d.payment_description)} onChange={(e) => set({ payment_description: e.target.value })} />
          </Field>
          <Field label="Expires after (minutes)">
            <Input type="number" min={2} max={10080} value={Number(d.payment_expiry_minutes ?? 30)} onChange={(e) => set({ payment_expiry_minutes: Math.min(10080, Math.max(2, Number(e.target.value) || 2)) })} />
          </Field>
          <p className="text-xs text-muted">{t("The chatbot waits here and continues down Paid or Expired. It only sends while the 24-hour window is open.")}</p>
        </>
      )}

      {kind === "webhook" && (
        <>
          <div className="grid grid-cols-[100px_1fr] gap-2">
            <Select aria-label={t("Method")} value={text(d.webhook_method) || "POST"} onChange={(e) => set({ webhook_method: e.target.value })}>
              {["GET", "POST", "PUT", "PATCH", "DELETE"].map((m) => (
                <option key={m}>{m}</option>
              ))}
            </Select>
            <Input aria-label="URL" value={text(d.webhook_url)} onChange={(e) => set({ webhook_url: e.target.value })} placeholder="https://api.example.com/hook" />
          </div>
          <PairsEditor<KV> label="Headers" value={asKv(d.webhook_headers)} onChange={(v) => set({ webhook_headers: v })} keys={["key", "value"]} placeholders={["Authorization", "Bearer …"]} blank={{ key: "", value: "" }} />
          <PairsEditor<KV> label="Query parameters" value={asKv(d.webhook_query_params)} onChange={(v) => set({ webhook_query_params: v })} keys={["key", "value"]} placeholders={["phone", "{{phone}}"]} blank={{ key: "", value: "" }} />
          {!["GET", "DELETE"].includes(text(d.webhook_method) || "POST") && (
            <Field label="JSON body" hint={VARIABLE_HINT}>
              <Textarea
                className="min-h-[110px] font-mono text-xs"
                value={String(d.webhook_body_template ?? "")}
                onChange={(e) => set({ webhook_body_template: e.target.value, webhook_body_type: "raw", webhook_body_content_type: "application/json" })}
                placeholder={'{ "phone": "{{phone}}", "name": "{{name}}" }'}
              />
            </Field>
          )}
          <PairsEditor<{ variableName: string; responsePath: string }>
            label="Save from the response"
            hint="Variable name and a JSON path in the response, e.g. data.order.status."
            value={rows<{ variableName: string; responsePath: string }>(d.webhook_response_variables).map((r) => ({ variableName: String(r.variableName ?? ""), responsePath: String(r.responsePath ?? "") }))}
            onChange={(v) => set({ webhook_response_variables: v.map((r) => ({ ...r, targetType: "variable" })) })}
            keys={["variableName", "responsePath"]}
            placeholders={["order_status", "data.status"]}
            blank={{ variableName: "", responsePath: "" }}
          />
          <Field label="Branch on status codes" hint="Optional, e.g. 200 and 404. Each code gets its own path; anything else follows the last path.">
            <ChipInput value={strings(d.webhook_expected_statuses)} onChange={(v) => set({ webhook_expected_statuses: v.filter((s) => /^[1-5]\d{2}$/.test(s)).slice(0, 20) })} placeholder="200, 404" />
          </Field>
          <Button variant="outline" size="sm" loading={testing} disabled={!text(d.webhook_url)} onClick={testWebhook}>
            Send a test request
          </Button>
          {testResult && (
            <div className="space-y-1 rounded-lg border border-border bg-surface-2 p-2 text-xs">
              <p className="font-medium">
                {testResult.status} {testResult.status_text ?? ""} {testResult.duration_ms !== undefined && <span className="text-muted">· {testResult.duration_ms} ms</span>}
              </p>
              <pre className="max-h-40 overflow-auto whitespace-pre-wrap break-all font-mono">{String(testResult.body ?? "").slice(0, 2000)}</pre>
              {(testResult.resolved_variables ?? []).map((v) => (
                <p key={v.name}>
                  <span className="font-medium">{v.name}</span> = {String(v.value ?? "")}
                </p>
              ))}
            </div>
          )}
        </>
      )}

      {kind === "google_sheet" && (
        <>
          {google.data && !google.data.connected && (
            <p className="rounded-lg bg-warning/10 px-3 py-2 text-xs text-warning">
              <T>Google isn&apos;t connected yet, so no rows will be added.</T>{" "}
              <Link href="/connectors/integrations" className="font-medium underline">
                <T>Connect Google</T>
              </Link>
            </p>
          )}
          <Field label="Spreadsheet" hint="Paste the spreadsheet link or its id. The connected Google account needs edit access.">
            <Input
              value={text(d.spreadsheet_id)}
              onChange={(e) => set({ spreadsheet_id: e.target.value })}
              onBlur={(e) => set({ spreadsheet_id: spreadsheetIdOf(e.target.value) })}
              placeholder="https://docs.google.com/spreadsheets/d/…"
            />
          </Field>
          <div className="grid grid-cols-2 gap-2">
            <Field label="Sheet (tab)">
              <Input value={text(d.sheet_name)} onChange={(e) => set({ sheet_name: e.target.value })} placeholder="Sheet1" />
            </Field>
            <Field label="Label">
              <Input value={text(d.spreadsheet_name)} onChange={(e) => set({ spreadsheet_name: e.target.value })} placeholder="Leads" />
            </Field>
          </div>
          <PairsEditor<{ name: string; value: string }>
            label="Columns"
            hint={`${t("Each step adds one row. Column names become the header row of an empty sheet.")} ${t(VARIABLE_HINT)}`}
            value={rows<{ name: string; value: string }>(d.row_values).map((r) => ({ name: String(r.name ?? ""), value: String(r.value ?? "") }))}
            onChange={(v) => set({ row_values: v, data_action: "append" })}
            keys={["name", "value"]}
            placeholders={["Column", "{{name}}"]}
            blank={{ name: "", value: "" }}
          />
        </>
      )}

      {kind === "start-ai-agent" && (
        <>
          <AiBotSelect value={text(d.ai_chatbot_id)} onChange={(id) => set({ ai_chatbot_id: id })} />
          <p className="text-sm text-muted">{t("The chatbot ends here and the AI agent answers from your knowledge base. It hands the chat to your team when the customer asks for a person.")}</p>
        </>
      )}
      {is("subscribe", "unsubscribe") && <p className="text-sm text-muted">{t("{description}. Nothing else to set up.", { description: t(spec.description) })}</p>}

      {kind !== "start" && (
        <Button variant="ghost" size="sm" className="text-danger" onClick={onDelete}>
          <Trash2 /> Delete step
        </Button>
      )}
    </div>
  )
}
