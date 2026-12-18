"use client"

import { useState } from "react"
import Link from "next/link"
import { useQuery } from "@tanstack/react-query"
import { toast } from "sonner"
import { botApi } from "@/api/automations.api"
import { phoneLinesApi, twilioLines, voiceBotsApi } from "@/api/phone.api"
import { TRIGGERS } from "@/components/bot-builder/node-types"
import { ChipInput } from "@/components/shared/chip-input"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Field, Select, Textarea } from "@/components/ui/input"
import { Checkbox } from "@/components/ui/switch"
import { errorMessage } from "@/lib/http"
import { useAuthStore } from "@/store/auth-store"
import type { BotFlow, BotTrigger } from "@/types/models"

export function startsWith(flow: Pick<BotFlow, "trigger_type" | "trigger_keywords" | "phone_lines">): string {
  const type = flow.trigger_type ?? "keyword"
  const words = flow.trigger_keywords ?? []
  if (type === "phone_call") {
    const lines = flow.phone_lines ?? []
    return lines.length ? `Calls to ${lines.map((l) => l.number).join(", ")}` : "No phone number yet"
  }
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
  const isVoice = flow.trigger_type === "phone_call"
  const [voice, setVoice] = useState(flow.voice ?? "")
  const [lineIds, setLineIds] = useState<string[]>((flow.phone_lines ?? []).map((l) => l.id))
  const roles = useAuthStore((s) => s.roles)
  const isAdmin = roles.includes("owner") || roles.includes("administrator")
  const voices = useQuery({ queryKey: ["phone", "voices"], queryFn: voiceBotsApi.voices, enabled: open && isVoice, staleTime: Infinity })
  const lines = useQuery({ queryKey: ["phone", "lines"], queryFn: phoneLinesApi.list, select: twilioLines, enabled: open && isVoice })
  const linesChanged = [...lineIds].sort().join() !== (flow.phone_lines ?? []).map((l) => l.id).sort().join()
  const save = async () => {
    setBusy(true)
    try {
      if (isVoice) {
        let saved = await botApi.update(flow.id, { voice: voice || null, description: description.trim() || null })
        if (isAdmin && linesChanged) saved = await botApi.phoneLines(flow.id, lineIds)
        onSaved(saved)
        toast.success("Voice flow settings saved")
        onClose()
        return
      }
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
      title={isVoice ? "Voice flow settings" : "Chatbot settings"}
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
        {isVoice && (
          <>
            <Field label="Answers calls to" hint={isAdmin ? "A number answered by this flow stops using its voice bot. The flow answers once it is live." : "Only administrators can change the numbers."}>
              <div className="space-y-1.5">
                {(lines.data ?? []).map((l) => (
                  <label key={l.id} className="flex items-center gap-2.5 rounded-lg border border-border px-3 py-2 text-sm">
                    <Checkbox
                      label={l.number}
                      checked={lineIds.includes(l.id)}
                      onCheckedChange={(v) => isAdmin && setLineIds((ids) => (v ? [...ids, l.id] : ids.filter((x) => x !== l.id)))}
                    />
                    <span className="min-w-0 flex-1">
                      <span className="block font-medium">{l.number}</span>
                      <span className="block text-xs text-muted">
                        {l.name}
                        {l.bot_flow_id && l.bot_flow_id !== flow.id ? ` · now answered by ${l.bot_flow_name ?? "another flow"}` : l.voice_bot_name ? ` · now answered by ${l.voice_bot_name}` : ""}
                      </span>
                    </span>
                  </label>
                ))}
                {lines.data && !lines.data.length && (
                  <p className="text-sm text-muted">
                    No phone number is connected yet.{" "}
                    <Link href="/calling/numbers" className="font-medium text-primary underline">
                      Connect a number
                    </Link>
                  </p>
                )}
              </div>
            </Field>
            <Field label="Voice" hint="Steps speak with this voice unless they pick another one.">
              <Select aria-label="Voice" value={voice} onChange={(e) => setVoice(e.target.value)}>
                <option value="">Joanna, English (United States)</option>
                {(voices.data ?? []).map((v) => (
                  <option key={v.id} value={v.id}>
                    {v.name}, {v.language_name}
                  </option>
                ))}
              </Select>
            </Field>
          </>
        )}
        {!isVoice && (
        <Field label="Start with" hint={TRIGGERS[trigger].hint}>
          <Select aria-label="Start with" value={trigger} onChange={(e) => setTrigger(e.target.value as BotTrigger)}>
            {Object.entries(TRIGGERS).filter(([k]) => k !== "phone_call").map(([k, t]) => (
              <option key={k} value={k}>
                {t.label}
              </option>
            ))}
          </Select>
        </Field>
        )}
        {!isVoice && trigger === "keyword" && (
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
