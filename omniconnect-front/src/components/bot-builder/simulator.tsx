"use client"

import { useEffect, useRef, useState } from "react"
import { GitBranch, Info, Phone, Play, RotateCcw, Send, Zap } from "lucide-react"
import { toast } from "sonner"
import { botApi, type BotGraph, type Simulation, type SimulationStep } from "@/api/automations.api"
import { ContactPicker } from "@/components/crm/crm-shared"
import { Button } from "@/components/ui/button"
import { Field, Input } from "@/components/ui/input"
import { errorMessage } from "@/lib/http"
import { useT } from "@/lib/i18n"
import { cn } from "@/lib/utils"

type Line = { from: "customer"; text: string } | ({ from: "bot" } & SimulationStep)

const ICONS = { action: Zap, branch: GitBranch, note: Info }
const ENDINGS = { completed: "The chatbot ends here.", handed_off: "The AI agent takes over here." }
const CALL_ENDINGS = { completed: "The call ends here.", handed_off: "The voice bot takes over the call here." }

/** Walk through the chatbot as it is on the canvas. Nothing is sent or saved. A voice flow shows what would be said and takes typed keys. */
export function Simulator({ flowId, graph, onVisited, voice = false }: { flowId: string; graph: () => BotGraph; onVisited: (ids: string[]) => void; voice?: boolean }) {
  const t = useT()
  const [contact, setContact] = useState<{ id: string; name: string } | null>(null)
  const [message, setMessage] = useState("")
  const [lines, setLines] = useState<Line[]>([])
  const [run, setRun] = useState<Simulation | null>(null)
  const [busy, setBusy] = useState(false)
  const end = useRef<HTMLDivElement>(null)

  useEffect(() => {
    end.current?.scrollIntoView({ block: "nearest", behavior: "smooth" })
  }, [lines])

  const send = async (input: { message?: string; outcome?: string; label?: string }) => {
    setBusy(true)
    try {
      const r = await botApi.simulate(flowId, { ...graph(), contact_id: contact?.id, message: input.message, outcome: input.outcome, state: run?.state ?? undefined })
      const said = input.message ?? input.label
      const next: Line[] = [...lines, ...(said ? [{ from: "customer" as const, text: said }] : []), ...r.steps.map((s) => ({ from: "bot" as const, ...s }))]
      setLines(next)
      setRun(r)
      setMessage("")
      onVisited(next.flatMap((l) => (l.from === "bot" ? [l.node_id] : [])))
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }

  const restart = () => {
    setLines([])
    setRun(null)
    onVisited([])
  }

  const waiting = run?.waiting ?? null
  const canType = voice ? waiting?.kind === "reply" || waiting?.kind === "keys" : !run || waiting?.kind === "reply"
  const keys = waiting?.kind === "keys"
  const variables = Object.entries(run?.variables ?? {})

  return (
    <div className="flex h-full flex-col gap-3 p-4">
      <div className="flex items-start gap-2">
        <div className="flex-1">
          <p className="font-display text-lg font-semibold">{t("Dry run")}</p>
          <p className="text-[13px] text-muted">{t(voice ? "Call in as a caller would: read what is said and type the keys. Nothing is dialled or saved." : "Answer as a customer would. Nothing is sent, saved or paid.")}</p>
        </div>
        {run && (
          <Button variant="ghost" size="sm" onClick={restart}>
            <RotateCcw /> Start again
          </Button>
        )}
      </div>
      {!run && (
        <Field label="Act as" hint="Optional. Uses this contact's name, attributes and tags.">
          <ContactPicker value={contact} onChange={setContact} />
        </Field>
      )}
      <div className="chat-wall scrollbar-thin flex min-h-[220px] flex-1 flex-col gap-2 overflow-y-auto rounded-xl p-3" aria-live="polite">
        {lines.length === 0 &&
          (voice ? (
            <div className="m-auto flex flex-col items-center gap-2 text-center text-sm text-muted">
              <Phone className="size-6 text-accent" />
              <Button size="sm" loading={busy} onClick={() => void send({})}>
                Start the call
              </Button>
            </div>
          ) : (
            <p className="m-auto flex flex-col items-center gap-2 text-center text-sm text-muted">
              <Play className="size-6 text-accent" />
              {t("Write the first message to begin.")}
            </p>
          ))}
        {lines.map((l, i) => {
          if (l.from === "customer")
            return (
              <p key={i} className="ml-auto w-fit max-w-[85%] whitespace-pre-wrap break-words rounded-2xl rounded-br-md bg-bubble-out px-3 py-2 text-sm">
                {l.text}
              </p>
            )
          if (l.kind !== "message") {
            const Icon = ICONS[l.kind]
            return (
              <p key={i} className="flex items-start gap-1.5 self-center rounded-lg bg-surface px-2.5 py-1 text-xs text-muted shadow-soft">
                <Icon className="mt-0.5 size-3.5 shrink-0 text-accent" /> {l.text}
              </p>
            )
          }
          return (
            <div key={i} className="w-fit max-w-[85%] rounded-2xl rounded-bl-md bg-bubble-in px-3 py-2 text-sm shadow-soft">
              <p className="whitespace-pre-wrap break-words">{l.text || t("(no text)")}</p>
              {l.options.length > 0 && <p className="mt-1.5 border-t border-border/60 pt-1 text-xs text-muted">{l.options.join(" · ")}</p>}
            </div>
          )
        })}
        {run && !waiting && (
          <p className={cn("self-center text-center text-xs", run.status === "error" ? "text-danger" : "text-muted")}>
            {run.error ?? t((voice ? CALL_ENDINGS : ENDINGS)[run.status as keyof typeof ENDINGS] ?? "")}
          </p>
        )}
        <div ref={end} />
      </div>
      {waiting && waiting.options.length > 0 && (
        <div className="space-y-1.5">
          {waiting.kind === "outcome" && <p className="text-xs text-muted">{t("What happens next?")}</p>}
          {keys && <p className="text-xs text-muted">{t("Press a key")}</p>}
          <div className="flex flex-wrap gap-1.5">
            {waiting.options.map((o) => (
              <button
                key={o.id ?? o.label}
                type="button"
                disabled={busy}
                onClick={() => send(o.id ? { outcome: o.id, label: o.label } : { message: o.label })}
                className="rounded-full border border-border bg-surface px-3 py-1 text-[13px] hover:border-primary/40 hover:text-primary disabled:opacity-50 pointer-coarse:py-2"
              >
                {o.label}
              </button>
            ))}
          </div>
        </div>
      )}
      {canType && (
        <form
          className="flex gap-2"
          onSubmit={(e) => {
            e.preventDefault()
            if (message.trim() && !busy) void send({ message: message.trim() })
          }}
        >
          <Input
            value={message}
            maxLength={1000}
            inputMode={keys ? "tel" : undefined}
            onChange={(e) => setMessage(keys ? e.target.value.replace(/[^0-9*#]/g, "") : e.target.value)}
            placeholder={keys ? "Keys, e.g. 1 or 1234#" : voice ? "What the caller says" : run ? "Reply as the customer" : "Hi, what does it cost?"}
            aria-label={voice ? "Caller input" : "Customer message"}
          />
          <Button type="submit" size="icon" aria-label="Send" loading={busy} disabled={!message.trim()}>
            <Send />
          </Button>
        </form>
      )}
      {variables.length > 0 && (
        <details className="text-xs text-muted">
          <summary className="cursor-pointer">{t("Saved answers ({n})", { n: variables.length })}</summary>
          <dl className="mt-1 space-y-0.5">
            {variables.map(([k, v]) => (
              <div key={k} className="flex gap-2">
                <dt className="font-medium text-fg">{k}</dt>
                <dd className="min-w-0 break-words">{v}</dd>
              </div>
            ))}
          </dl>
        </details>
      )}
    </div>
  )
}
