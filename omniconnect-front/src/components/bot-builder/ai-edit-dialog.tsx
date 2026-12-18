"use client"

import { useState } from "react"
import { Sparkles } from "lucide-react"
import { toast } from "sonner"
import { aiApi, type BotGraph, type GeneratedFlow } from "@/api/automations.api"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Textarea } from "@/components/ui/input"
import { AI_NOT_CONFIGURED, isAiUnavailable } from "@/hooks/use-ai-status"
import { errorMessage } from "@/lib/http"
import { useT } from "@/lib/i18n"

const IDEAS = ["Ask for the email address before ending", "Add an option to talk to a person", "Make every message shorter and friendlier"]

/** Describe a change; the AI returns the whole chatbot with it. The caller puts it on the canvas as one undoable step. */
export function AiEditDialog({ open, onClose, graph, onChanged }: { open: boolean; onClose: () => void; graph: () => BotGraph; onChanged: (flow: GeneratedFlow) => void }) {
  const t = useT()
  const [text, setText] = useState("")
  const [busy, setBusy] = useState(false)
  const run = async () => {
    setBusy(true)
    try {
      const flow = await aiApi.editFlow({ instruction: text.trim(), ...graph() })
      if (flow.available === false) {
        toast.error(AI_NOT_CONFIGURED)
        return
      }
      onChanged(flow)
      setText("")
      onClose()
    } catch (e) {
      toast.error(isAiUnavailable(e) ? AI_NOT_CONFIGURED : errorMessage(e))
    } finally {
      setBusy(false)
    }
  }
  return (
    <Dialog
      open={open}
      onClose={onClose}
      title="Change this chatbot with AI"
      description="Say what should change. You see the result on the canvas and can undo it; nothing is saved yet."
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button variant="accent" loading={busy} disabled={text.trim().length < 5} onClick={run}>
            <Sparkles /> Make the change
          </Button>
        </>
      }
    >
      <div className="space-y-3">
        <Textarea value={text} maxLength={1000} onChange={(e) => setText(e.target.value)} className="min-h-[110px]" aria-label={t("What to change")} placeholder="After the customer picks Support, ask for the order number and mark the chat pending." data-autofocus />
        <div className="flex flex-wrap gap-1.5">
          {IDEAS.map((s) => (
            <button key={s} type="button" onClick={() => setText(t(s))} className="rounded-full border border-border px-3 py-1 text-[13px] text-muted hover:border-primary/40 hover:text-fg">
              {t(s)}
            </button>
          ))}
        </div>
      </div>
    </Dialog>
  )
}
