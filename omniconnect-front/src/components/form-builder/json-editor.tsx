"use client"

import { useState } from "react"
import { whatsappFlowsApi } from "@/api/automations.api"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Textarea } from "@/components/ui/input"
import { useMutate } from "@/hooks/use-mutate"
import type { WhatsAppFlow } from "@/types/models"
import { useT } from "@/lib/i18n"

/** The form as Meta's Flow JSON, for parts the builder doesn't offer. */
export function JsonEditor({ flow, onClose, onSaved }: { flow: WhatsAppFlow; onClose: () => void; onSaved: (flow: WhatsAppFlow) => void }) {
  const t = useT()
  const [text, setText] = useState(() => JSON.stringify(flow.json ?? {}, null, 2))
  const [error, setError] = useState("")
  const editable = flow.status === "DRAFT"
  const save = useMutate((json: unknown) => whatsappFlowsApi.update(flow.id, { json }), { success: "JSON saved", onSuccess: (r) => onSaved(r as WhatsAppFlow) })
  return (
    <Dialog
      open
      onClose={onClose}
      size="lg"
      title={t("JSON: {name}", { name: flow.name })}
      description={editable ? "The last saved version, in Meta's Flow JSON format. Saving here replaces the questions in the builder." : "Meta's Flow JSON format. This form can't be changed."}
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            {editable ? "Cancel" : "Close"}
          </Button>
          {editable && (
            <Button
              loading={save.isPending}
              onClick={() => {
                try {
                  const parsed = JSON.parse(text)
                  setError("")
                  save.mutate(parsed)
                } catch (e) {
                  setError((e as Error).message)
                }
              }}
            >
              Save JSON
            </Button>
          )}
        </>
      }
    >
      <Textarea aria-label={t("Flow JSON")} value={text} readOnly={!editable} onChange={(e) => setText(e.target.value)} className="min-h-[360px] font-mono text-xs" spellCheck={false} />
      {error && <p className="mt-2 text-xs text-danger">{t("Invalid JSON: {error}", { error })}</p>}
    </Dialog>
  )
}
