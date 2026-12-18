"use client"

import { useState } from "react"
import { motion } from "framer-motion"
import { Bot, Send, Sparkles } from "lucide-react"
import { toast } from "sonner"
import { aiApi } from "@/api/automations.api"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { AI_NOT_CONFIGURED, isAiUnavailable } from "@/hooks/use-ai-status"
import { errorMessage } from "@/lib/http"
import { useT } from "@/lib/i18n"

type Turn = { q: string; a: string; sources: string[] }

/** Ask an AI agent what a customer might. Nothing is sent to anyone. */
export function AgentPlayground({ botId, suggestions = [] }: { botId?: string; suggestions?: string[] }) {
  const t = useT()
  const [question, setQuestion] = useState("")
  const [thread, setThread] = useState<Turn[]>([])
  const [asking, setAsking] = useState<string | null>(null)

  const ask = async (text: string) => {
    const q = text.trim()
    if (!q || asking) return
    setAsking(q)
    setQuestion("")
    try {
      // The last few turns give the agent context for follow-up questions.
      const history = thread.slice(-4).flatMap((x) => [
        { role: "user" as const, content: x.q },
        { role: "assistant" as const, content: x.a },
      ])
      const res = await aiApi.ask({ question: q, history, ai_chatbot_id: botId })
      if (!res.available || !res.hasKnowledge) {
        toast.info(t(res.available ? "Add knowledge base entries or notes first. The agent only answers from what you give it." : AI_NOT_CONFIGURED))
        setQuestion(q)
        return
      }
      setThread((th) => [...th, { q, a: res.answer, sources: res.sources ?? [] }])
    } catch (err) {
      toast.error(t(isAiUnavailable(err) ? AI_NOT_CONFIGURED : errorMessage(err)))
      setQuestion(q)
    } finally {
      setAsking(null)
    }
  }

  const mine = (text: string) => (
    <motion.div initial={{ opacity: 0, y: 6 }} animate={{ opacity: 1, y: 0 }} className="ml-auto w-fit max-w-[85%] rounded-2xl rounded-br-md bg-bubble-out px-3 py-2 text-sm">
      {text}
    </motion.div>
  )

  return (
    <div className="flex flex-1 flex-col gap-3">
      <div className="chat-wall scrollbar-thin flex max-h-[50dvh] min-h-[260px] flex-1 flex-col gap-2 overflow-y-auto rounded-xl p-3" aria-live="polite">
        {thread.length === 0 && !asking && (
          <div className="m-auto flex flex-col items-center gap-2 text-center text-sm text-muted">
            <Bot className="size-6 text-accent" />
            {t("Ask a question to test the agent.")}
          </div>
        )}
        {thread.map((turn, i) => (
          <div key={i} className="space-y-2">
            {mine(turn.q)}
            <motion.div initial={{ opacity: 0, y: 6 }} animate={{ opacity: 1, y: 0 }} className="w-fit max-w-[85%] whitespace-pre-wrap rounded-2xl rounded-bl-md bg-bubble-in px-3 py-2 text-sm shadow-soft">
              <span className="mb-0.5 flex items-center gap-1 text-[11px] font-medium text-accent">
                <Sparkles className="size-3" /> {t("AI agent")}
              </span>
              {turn.a}
              {turn.sources.length > 0 && <span className="mt-1.5 block border-t border-border/60 pt-1 text-[11px] text-muted">{t("Closest knowledge: {sources}", { sources: turn.sources.join(", ") })}</span>}
            </motion.div>
          </div>
        ))}
        {asking && (
          <>
            {mine(asking)}
            <div className="flex w-14 items-center justify-center gap-1 rounded-full bg-bubble-in py-2 shadow-soft" role="status" aria-label={t("The agent is writing")}>
              {[0, 1, 2].map((d) => (
                <motion.span key={d} className="size-1.5 rounded-full bg-accent" animate={{ y: [0, -3, 0] }} transition={{ duration: 0.8, repeat: Infinity, delay: d * 0.15 }} />
              ))}
            </div>
          </>
        )}
      </div>
      {suggestions.length > 0 && thread.length === 0 && (
        <div className="flex flex-wrap gap-1.5">
          {suggestions.map((s) => (
            <button key={s} type="button" disabled={!!asking} onClick={() => ask(s)} className="rounded-full border border-border px-3 py-1 text-[13px] text-muted hover:border-primary/40 hover:text-fg">
              {s}
            </button>
          ))}
        </div>
      )}
      <form
        onSubmit={(e) => {
          e.preventDefault()
          void ask(question)
        }}
        className="flex gap-2"
      >
        <Input value={question} onChange={(e) => setQuestion(e.target.value)} placeholder="Do you ship to Canada?" aria-label="Question for the AI agent" maxLength={2000} />
        <Button type="submit" size="icon" aria-label="Ask" loading={!!asking} disabled={!question.trim()}>
          <Send />
        </Button>
      </form>
    </div>
  )
}
