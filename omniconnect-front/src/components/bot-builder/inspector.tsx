"use client"

import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { Plus, Trash2, Upload, X } from "lucide-react"
import { toast } from "sonner"
import { botApi } from "@/api/automations.api"
import { messageTemplatesApi } from "@/api/templates.api"
import { attributeKeysApi, tagsApi } from "@/api/contacts.api"
import { usersApi, teamsApi } from "@/api/settings.api"
import { Button } from "@/components/ui/button"
import { Field, Input, Select, Textarea } from "@/components/ui/input"
import { errorMessage } from "@/lib/http"
import { NODE_SPECS } from "@/components/bot-builder/node-types"
import type { FlowNode } from "@/components/bot-builder/bot-node"

function OptionsEditor({ value, onChange, max, label }: { value: string[]; onChange: (v: string[]) => void; max: number; label: string }) {
  return (
    <Field label={label} hint={`Up to ${max}. Each option gets its own path on the canvas.`}>
      <div className="space-y-1.5">
        {value.map((v, i) => (
          <div key={i} className="flex gap-1.5">
            <Input className="h-9" maxLength={label === "Buttons" ? 20 : 24} value={v} onChange={(e) => onChange(value.map((x, j) => (j === i ? e.target.value : x)))} aria-label={`${label} ${i + 1}`} />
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

export function Inspector({
  flowId,
  node,
  onChange,
  onDelete,
}: {
  flowId: string
  node: FlowNode
  onChange: (data: Record<string, unknown>) => void
  onDelete: () => void
}) {
  const d = node.data
  const set = (patch: Record<string, unknown>) => onChange({ ...d, ...patch })
  const kind = node.type
  const spec = NODE_SPECS[kind]
  const templates = useQuery({ queryKey: ["templates", "names"], queryFn: messageTemplatesApi.names, enabled: kind === "template" })
  const attrs = useQuery({ queryKey: ["attribute-keys", "names"], queryFn: attributeKeysApi.names, enabled: kind === "question" || kind === "condition" })
  const tags = useQuery({ queryKey: ["tags", "names"], queryFn: tagsApi.names, enabled: kind === "tag" })
  const users = useQuery({ queryKey: ["users", "names"], queryFn: usersApi.names, enabled: kind === "assign" })
  const teams = useQuery({ queryKey: ["teams", "names"], queryFn: teamsApi.names, enabled: kind === "assign" })
  const [testing, setTesting] = useState(false)
  const [uploading, setUploading] = useState(false)

  const testWebhook = async () => {
    setTesting(true)
    try {
      let body: unknown = undefined
      if (d.body) {
        try {
          body = JSON.parse(String(d.body))
        } catch {
          body = d.body
        }
      }
      const r = await botApi.testWebhook({ url: String(d.url), method: String(d.method), body })
      toast.success(`Responded with ${r.status}`)
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setTesting(false)
    }
  }

  return (
    <div className="space-y-4 p-4">
      <div>
        <p className="font-display text-lg font-semibold">{spec.label}</p>
        <p className="text-[13px] text-muted">{spec.description}</p>
      </div>

      {["message", "buttons", "list", "question"].includes(kind) && (
        <Field label="Message" hint="Use {{contact.name}} or {{attribute.city}} to personalise.">
          <Textarea value={String(d.text ?? "")} onChange={(e) => set({ text: e.target.value })} className="min-h-[110px]" />
        </Field>
      )}
      {kind === "buttons" && <OptionsEditor label="Buttons" max={3} value={(d.buttons as string[]) ?? []} onChange={(buttons) => set({ buttons })} />}
      {kind === "list" && (
        <>
          <Field label="Menu button label">
            <Input maxLength={20} value={String(d.button_label ?? "")} onChange={(e) => set({ button_label: e.target.value })} />
          </Field>
          <OptionsEditor label="Options" max={10} value={(d.items as string[]) ?? []} onChange={(items) => set({ items })} />
        </>
      )}
      {kind === "question" && (
        <>
          <Field label="Save the answer to">
            <Select value={String(d.save_to ?? "")} onChange={(e) => set({ save_to: e.target.value })}>
              <option value="">Don&apos;t save</option>
              <option value="name">Contact name</option>
              <option value="email">Contact email</option>
              {(Array.isArray(attrs.data) ? attrs.data : []).map((a) => (
                <option key={a} value={`attribute:${a}`}>
                  Attribute: {a}
                </option>
              ))}
            </Select>
          </Field>
          <Field label="Expect">
            <Select value={String(d.validation ?? "text")} onChange={(e) => set({ validation: e.target.value })}>
              <option value="text">Any text</option>
              <option value="number">A number</option>
              <option value="email">An email address</option>
              <option value="date">A date</option>
            </Select>
          </Field>
        </>
      )}
      {kind === "media" && (
        <>
          <Field label="Type">
            <Select value={String(d.media_type)} onChange={(e) => set({ media_type: e.target.value })}>
              <option value="image">Image</option>
              <option value="video">Video</option>
              <option value="audio">Audio</option>
              <option value="document">Document</option>
            </Select>
          </Field>
          <Field label="File">
            <div className="flex gap-2">
              <Input value={String(d.url ?? "")} onChange={(e) => set({ url: e.target.value })} placeholder="https://" />
              <label className="inline-flex h-10 cursor-pointer items-center rounded-[10px] border border-border px-3 hover:bg-surface-2" aria-label="Upload file">
                <Upload className="size-4" />
                <input
                  type="file"
                  hidden
                  disabled={uploading}
                  onChange={async (e) => {
                    const f = e.target.files?.[0]
                    if (!f) return
                    setUploading(true)
                    try {
                      const r = await botApi.uploadMedia(flowId, f)
                      set({ url: r.url })
                    } catch (err) {
                      toast.error(errorMessage(err))
                    } finally {
                      setUploading(false)
                    }
                  }}
                />
              </label>
            </div>
          </Field>
          <Field label="Caption">
            <Input value={String(d.caption ?? "")} onChange={(e) => set({ caption: e.target.value })} />
          </Field>
        </>
      )}
      {kind === "template" && (
        <Field label="Template">
          <Select
            value={`${d.template_name ?? ""}|${d.language ?? ""}`}
            onChange={(e) => {
              const [template_name, language] = e.target.value.split("|")
              set({ template_name, language })
            }}
          >
            <option value="|">Choose a template</option>
            {templates.data?.map((t) => (
              <option key={t.id} value={`${t.name}|${t.language}`}>
                {t.name} ({t.language})
              </option>
            ))}
          </Select>
        </Field>
      )}
      {kind === "condition" && (
        <>
          <Field label="Check">
            <Select value={String(d.field)} onChange={(e) => set({ field: e.target.value })}>
              <option value="message">The last message</option>
              <option value="tag">Contact tags</option>
              <option value="business_hours">Business hours</option>
              {(Array.isArray(attrs.data) ? attrs.data : []).map((a) => (
                <option key={a} value={`attribute:${a}`}>
                  Attribute: {a}
                </option>
              ))}
            </Select>
          </Field>
          <Field label="Operator">
            <Select value={String(d.operator)} onChange={(e) => set({ operator: e.target.value })}>
              <option value="contains">contains</option>
              <option value="equals">is exactly</option>
              <option value="not_equals">is not</option>
              <option value="is_set">has any value</option>
              <option value="greater_than">is greater than</option>
              <option value="less_than">is less than</option>
            </Select>
          </Field>
          {d.operator !== "is_set" && (
            <Field label="Value">
              <Input value={String(d.value ?? "")} onChange={(e) => set({ value: e.target.value })} />
            </Field>
          )}
        </>
      )}
      {kind === "delay" && (
        <Field label="Seconds to wait" hint="Gives the customer a moment to read before the next message.">
          <Input type="number" min={1} max={86400} value={Number(d.seconds ?? 0)} onChange={(e) => set({ seconds: Number(e.target.value) })} />
        </Field>
      )}
      {kind === "assign" && (
        <>
          <Field label="Agent">
            <Select value={String(d.assignee_id ?? "")} onChange={(e) => set({ assignee_id: e.target.value })}>
              <option value="">Next available agent</option>
              {users.data?.map((u) => (
                <option key={u.id} value={u.id}>
                  {u.name}
                </option>
              ))}
            </Select>
          </Field>
          <Field label="Team">
            <Select value={String(d.team_id ?? "")} onChange={(e) => set({ team_id: e.target.value })}>
              <option value="">Any team</option>
              {teams.data?.map((t) => (
                <option key={t.id} value={t.id}>
                  {t.name}
                </option>
              ))}
            </Select>
          </Field>
        </>
      )}
      {kind === "tag" && (
        <Field label="Tag">
          <Input list="bot-tags" value={String(d.tag ?? "")} onChange={(e) => set({ tag: e.target.value })} />
          <datalist id="bot-tags">
            {(Array.isArray(tags.data) ? tags.data : []).map((t) => (
              <option key={t} value={t} />
            ))}
          </datalist>
        </Field>
      )}
      {kind === "webhook" && (
        <>
          <div className="grid grid-cols-[100px_1fr] gap-2">
            <Select aria-label="Method" value={String(d.method)} onChange={(e) => set({ method: e.target.value })}>
              {["GET", "POST", "PUT", "PATCH"].map((m) => (
                <option key={m}>{m}</option>
              ))}
            </Select>
            <Input aria-label="URL" value={String(d.url ?? "")} onChange={(e) => set({ url: e.target.value })} placeholder="https://api.example.com/hook" />
          </div>
          <Field label="JSON body" hint="Variables like {{contact.phone}} are filled in at run time.">
            <Textarea className="min-h-[110px] font-mono text-xs" value={String(d.body ?? "")} onChange={(e) => set({ body: e.target.value })} />
          </Field>
          <Button variant="outline" size="sm" loading={testing} disabled={!d.url} onClick={testWebhook}>
            Send a test request
          </Button>
        </>
      )}
      {kind === "ai" && (
        <Field label="Extra instructions" hint="The AI agent answers from your knowledge base and hands over when unsure.">
          <Textarea value={String(d.instructions ?? "")} onChange={(e) => set({ instructions: e.target.value })} />
        </Field>
      )}

      {kind !== "start" && (
        <Button variant="ghost" size="sm" className="text-danger" onClick={onDelete}>
          <Trash2 /> Delete step
        </Button>
      )}
    </div>
  )
}
