"use client"

import { useState } from "react"
import { useQueryClient, type QueryKey } from "@tanstack/react-query"
import { AlertTriangle, Check, CircleSlash, Clock, Wand2, X } from "lucide-react"
import { toast } from "sonner"
import { copilotApi, type CopilotAction } from "@/api/copilot.api"
import { confirm } from "@/components/shared/confirm"
import { Badge, type Tone } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { errorMessage } from "@/lib/http"
import { useT } from "@/lib/i18n"

/** Lists to reload after a change, by action type. */
const REFRESH: Record<string, QueryKey[]> = {
  close_chats: [["conversations"], ["conversation"], ["inbox-summary"]],
  reopen_chats: [["conversations"], ["conversation"], ["inbox-summary"]],
  assign_chats: [["conversations"], ["conversation"], ["inbox-summary"]],
  tag_chats: [["conversations"], ["conversation"], ["tags"]],
  create_quick_reply: [["canned-responses"]],
  tag_contacts: [["contacts"], ["contact"], ["tags"], ["conversations"]],
  create_contact: [["contacts"]],
  create_deal: [["deals"], ["pipelines"], ["pipeline-stats"]],
  switch_chatbot: [["bot-flows"], ["bot"]],
  switch_rule: [["rules"]],
  switch_ai_agent: [["ai-chatbots"]],
  create_campaign_draft: [["campaigns"]],
  unschedule_campaign: [["campaigns"]],
  pause_voice_campaign: [["voice-campaigns"]],
  switch_ad: [["ads"]],
}

const STATUS: Record<string, { label: string; tone: Tone }> = {
  confirmed: { label: "Done", tone: "success" },
  failed: { label: "Not done", tone: "danger" },
  cancelled: { label: "Cancelled", tone: "neutral" },
  expired: { label: "Expired", tone: "neutral" },
  running: { label: "In progress", tone: "info" },
}

/** A suggested change with its preview. It runs only when the person presses Confirm. */
export function CopilotActionCard({ action, onChange }: { action: CopilotAction; onChange: (a: CopilotAction) => void }) {
  const t = useT()
  const qc = useQueryClient()
  const [busy, setBusy] = useState<"confirm" | "cancel" | null>(null)
  const open = action.status === "proposed"
  const badge = STATUS[action.status]

  const answer = async (kind: "confirm" | "cancel") => {
    if (kind === "confirm" && action.warning) {
      const ok = await confirm({ title: action.title, description: action.warning, confirmLabel: "Confirm" })
      if (!ok) return
    }
    setBusy(kind)
    try {
      const next = kind === "confirm" ? await copilotApi.confirmAction(action.id) : await copilotApi.cancelAction(action.id)
      onChange(next)
      if (next.status === "confirmed") {
        REFRESH[next.type]?.forEach((queryKey) => qc.invalidateQueries({ queryKey }))
        toast.success(next.result ?? t("Done"))
      } else if (next.status === "failed") {
        toast.error(next.error ?? t("This could not be done."))
      }
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setBusy(null)
    }
  }

  return (
    <div className="rounded-xl border border-border p-3.5">
      <div className="flex items-start justify-between gap-3">
        <p className="flex min-w-0 items-start gap-2 text-sm font-medium">
          <Wand2 className="mt-0.5 size-4 shrink-0 text-primary" />
          <span className="break-words">{action.title}</span>
        </p>
        {badge && (
          <Badge tone={badge.tone} className="shrink-0">
            {t(badge.label)}
          </Badge>
        )}
      </div>
      {action.details.length > 0 && (
        <ul className="mt-2 space-y-0.5 pl-6 text-[13px] text-muted">
          {action.details.map((d, i) => (
            <li key={i} className="break-words">
              {d}
            </li>
          ))}
        </ul>
      )}
      {open && action.warning && (
        <p className="mt-2.5 flex items-start gap-2 rounded-lg bg-warning-soft px-2.5 py-2 text-[13px] text-warning">
          <AlertTriangle className="mt-0.5 size-3.5 shrink-0" /> {action.warning}
        </p>
      )}
      {action.status === "confirmed" && action.result && (
        <p className="mt-2.5 flex items-start gap-2 text-[13px] text-success">
          <Check className="mt-0.5 size-3.5 shrink-0" /> {action.result}
        </p>
      )}
      {action.status === "failed" && action.error && (
        <p className="mt-2.5 flex items-start gap-2 text-[13px] text-danger" role="alert">
          <CircleSlash className="mt-0.5 size-3.5 shrink-0" /> {action.error}
        </p>
      )}
      {action.status === "expired" && (
        <p className="mt-2.5 flex items-start gap-2 text-[13px] text-muted">
          <Clock className="mt-0.5 size-3.5 shrink-0" /> {t("Suggestions can be confirmed for 30 minutes. Ask again to get a fresh one.")}
        </p>
      )}
      {open && (
        <div className="mt-3 flex gap-2">
          <Button size="sm" loading={busy === "confirm"} disabled={!!busy} onClick={() => void answer("confirm")}>
            <Check /> Confirm
          </Button>
          <Button size="sm" variant="ghost" loading={busy === "cancel"} disabled={!!busy} onClick={() => void answer("cancel")}>
            <X /> Cancel
          </Button>
        </div>
      )}
    </div>
  )
}
