"use client"

import { useState } from "react"
import { toast } from "sonner"
import { botApi } from "@/api/automations.api"
import { TRIGGERS } from "@/components/bot-builder/node-types"
import { ChipInput } from "@/components/shared/chip-input"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Field, Select, Textarea } from "@/components/ui/input"
import { errorMessage } from "@/lib/http"
import type { BotFlow, BotTrigger } from "@/types/models"

export function startsWith(flow: Pick<BotFlow, "trigger_type" | "trigger_keywords">): string {
  const type = flow.trigger_type ?? "keyword"
  const words = flow.trigger_keywords ?? []
  if (type !== "keyword") return TRIGGERS[type].label
  return words.length ? `On ${words.slice(0, 3).map((w) => `“${w}”`).join(", ")}${words.length > 3 ? ` and ${words.length - 3} more` : ""}` : "No keyword yet. A rule or a teammate can start it."
}

/** What starts the chatbot, and its description. */
export function FlowSettingsDialog({ flow, open, onClose, onSaved }: { flow: BotFlow; open: boolean; onClose: () => void; onSaved: (f: BotFlow) => void }) {
  const [trigger, setTrigger] = useState<BotTrigger>(flow.trigger_type ?? "keyword")
  const [keywords, setKeywords] = useState<string[]>(flow.trigger_keywords ?? [])
  const [match, setMatch] = useState<"exact" | "contains">(flow.trigger_match === "contains" ? "contains" : "exact")
  const [description, setDescription] = useState(flow.description ?? "")
  const [busy, setBusy] = useState(false)
  const save = async () => {
    setBusy(true)
    try {
      onSaved(await botApi.update(flow.id, { trigger_type: trigger, trigger_keywords: keywords, trigger_match: match, description: description.trim() || null }))
      toast.success("Chatbot settings saved")
      onClose()
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }
  return (
    <Dialog
      open={open}
      onClose={onClose}
      title="Chatbot settings"
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button loading={busy} onClick={save}>
            Save settings
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        <Field label="Start with" hint={TRIGGERS[trigger].hint}>
          <Select aria-label="Start with" value={trigger} onChange={(e) => setTrigger(e.target.value as BotTrigger)}>
            {Object.entries(TRIGGERS).map(([k, t]) => (
              <option key={k} value={k}>
                {t.label}
              </option>
            ))}
          </Select>
        </Field>
        {trigger === "keyword" && (
          <>
            <Field label="Start keywords" hint="Leave empty to start it only from a rule or a teammate.">
              <ChipInput value={keywords} onChange={setKeywords} placeholder="track, order status" />
            </Field>
            <Field label="Match">
              <Select aria-label="Match" value={match} onChange={(e) => setMatch(e.target.value as "exact" | "contains")}>
                <option value="exact">The whole message is the keyword</option>
                <option value="contains">The message contains the keyword</option>
              </Select>
            </Field>
          </>
        )}
        <Field label="Description">
          <Textarea aria-label="Description" value={description} onChange={(e) => setDescription(e.target.value)} className="min-h-[70px]" maxLength={5000} />
        </Field>
      </div>
    </Dialog>
  )
}
