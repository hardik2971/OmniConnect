"use client"

import { useEffect, useRef, useState } from "react"
import Link from "next/link"
import { useRouter } from "next/navigation"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import { ArrowRight, ArrowUp, Bot, History, MessageSquarePlus, Sparkles, Trash2 } from "lucide-react"
import { toast } from "sonner"
import { create } from "zustand"
import { aiApi } from "@/api/automations.api"
import { copilotApi, type CopilotAction, type CopilotChat, type CopilotMessage } from "@/api/copilot.api"
import { CopilotActionCard } from "@/components/assistant/copilot-action-card"
import { generatedGraph } from "@/components/bot-builder/graph"
import { importDraft } from "@/components/bot-builder/import-draft"
import { confirm } from "@/components/shared/confirm"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { Button } from "@/components/ui/button"
import { Sheet } from "@/components/ui/dialog"
import { Textarea } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { useAiEnabled } from "@/hooks/use-ai-enabled"
import { useMutate } from "@/hooks/use-mutate"
import { errorMessage } from "@/lib/http"
import { translate, useT } from "@/lib/i18n"
import { canAccess, type AppModule } from "@/lib/rbac"
import { cn, timeAgo } from "@/lib/utils"
import { useAuthStore } from "@/store/auth-store"
import { useUiStore } from "@/store/ui-store"

const STARTERS: { text: string; module: AppModule }[] = [
  { text: "Summarize my unresolved chats", module: "inbox" },
  { text: "How are we doing this month?", module: "dashboard" },
  { text: "Which campaign got the most replies?", module: "campaigns" },
  { text: "How much are my open deals worth?", module: "crm" },
  { text: "Assign the unassigned chats to me", module: "inbox" },
  { text: "Make a chatbot that asks customers for feedback", module: "automation" },
  { text: "Make a sales chatbot for my online store", module: "automation" },
]

const greeting = () => {
  const h = new Date().getHours()
  return h < 12 ? "Good morning" : h < 18 ? "Good afternoon" : "Good evening"
}

/** Opens from the top bar or the page finder. Hidden when the server has no AI. */
export function AssistantPanel() {
  const enabled = useAiEnabled()
  const { open, question } = useUiStore((s) => s.assistant)
  const close = useUiStore((s) => s.closeAssistant)
  const t = useT()
  if (!enabled) return null
  return (
    <Sheet
      open={open}
      onClose={close}
      title={
        <span className="flex items-center gap-2">
          <Sparkles className="size-4 text-primary" /> {t("Assistant")}
        </span>
      }
      className="w-full sm:w-[460px]"
    >
      <AssistantChat question={question} onLeave={close} />
    </Sheet>
  )
}

/** The chat you were in stays open when the panel is closed and opened again. `owner` is the person and workspace it belongs to. */
const useOpenChat = create<{ owner: string; chat: CopilotChat | null }>(() => ({ owner: "", chat: null }))

function AssistantChat({ question, onLeave }: { question?: string; onLeave: () => void }) {
  const t = useT()
  const qc = useQueryClient()
  const userName = useAuthStore((s) => s.user?.name)
  const owner = useAuthStore((s) => `${s.user?.id}:${s.business?.id}`)
  const roles = useAuthStore((s) => s.roles)
  const [hello] = useState(greeting)
  const chat = useOpenChat((s) => (s.owner === owner ? s.chat : null))
  const [view, setView] = useState<"chat" | "history">("chat")
  const [text, setText] = useState(question ?? "")
  const [asked, setAsked] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  const end = useRef<HTMLDivElement>(null)

  const setChat = (c: CopilotChat | null) => useOpenChat.setState({ owner, chat: c })

  useEffect(() => {
    end.current?.scrollIntoView({ block: "end" })
  }, [chat, asked, error, view])

  const ask = async (message: string) => {
    const m = message.trim()
    if (!m || asked) return
    setAsked(m)
    setText("")
    setError(null)
    try {
      setChat(await copilotApi.ask({ message: m, thread_id: chat?.id }))
      qc.invalidateQueries({ queryKey: ["copilot-threads"] })
    } catch (e) {
      setError(errorMessage(e))
      setText(m)
    } finally {
      setAsked(null)
    }
  }

  const starters = STARTERS.filter((s) => canAccess(roles, s.module)).slice(0, 4)
  const empty = !chat && !asked

  return (
    <div className="flex h-full flex-col">
      <div className="flex items-center gap-1 border-b border-border px-3 py-1.5">
        <Button variant="ghost" size="sm" disabled={!!asked} onClick={() => { setChat(null); setError(null); setView("chat") }}>
          <MessageSquarePlus /> New chat
        </Button>
        <Button variant="ghost" size="sm" disabled={!!asked} aria-pressed={view === "history"} onClick={() => setView(view === "history" ? "chat" : "history")}>
          <History /> Earlier chats
        </Button>
      </div>

      {view === "history" ? (
        <div className="scrollbar-thin min-h-0 flex-1 overflow-y-auto p-3">
          <Threads
            current={chat?.id}
            onOpen={(c) => { setChat(c); setError(null); setView("chat") }}
            onRemoved={(id) => { if (id === chat?.id) setChat(null) }}
          />
        </div>
      ) : (
        <>
          <div className="scrollbar-thin min-h-0 flex-1 space-y-4 overflow-y-auto px-5 py-4" aria-live="polite">
            {empty && (
              <div className="space-y-4 pt-6">
                <div>
                  <p className="font-display text-xl font-semibold">
                    {t(hello)}
                    {userName ? `, ${userName.split(" ")[0]}` : ""}
                  </p>
                  <p className="mt-1 text-sm text-muted">{t("Ask about your chats, campaigns and sales, have a chatbot drafted, or ask for changes you then confirm.")}</p>
                </div>
                <ul className="space-y-2">
                  {starters.map((s) => (
                    <li key={s.text}>
                      <button
                        onClick={() => void ask(t(s.text))}
                        className="flex w-full items-center justify-between gap-3 rounded-xl border border-border px-3.5 py-2.5 text-left text-sm transition-colors hover:border-primary/50 hover:bg-primary-soft/40"
                      >
                        {t(s.text)}
                        <ArrowRight className="size-4 shrink-0 text-muted" />
                      </button>
                    </li>
                  ))}
                </ul>
              </div>
            )}
            {chat?.messages.map((m) => (
              <Message
                key={m.id}
                message={m}
                onLeave={onLeave}
                onAction={(a) => {
                  const current = useOpenChat.getState().chat
                  if (current?.id !== chat.id) return
                  setChat({ ...current, messages: current.messages.map((x) => (x.id === m.id ? { ...x, actions: x.actions.map((y) => (y.id === a.id ? a : y)) } : x)) })
                }}
              />
            ))}
            {asked && (
              <>
                <UserBubble>{asked}</UserBubble>
                <p className="flex items-center gap-2 text-sm text-muted" role="status">
                  <Sparkles className="size-4 animate-pulse text-primary" /> {t("Thinking…")}
                </p>
              </>
            )}
            {error && (
              <p className="rounded-xl bg-danger-soft px-3.5 py-2.5 text-sm text-danger" role="alert">
                {error}
              </p>
            )}
            <div ref={end} />
          </div>
          <form
            className="border-t border-border px-4 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))]"
            onSubmit={(e) => {
              e.preventDefault()
              void ask(text)
            }}
          >
            <div className="relative">
              <Textarea
                value={text}
                maxLength={2000}
                rows={2}
                onChange={(e) => setText(e.target.value)}
                onKeyDown={(e) => {
                  if (e.key === "Enter" && !e.shiftKey && !e.nativeEvent.isComposing) {
                    e.preventDefault()
                    void ask(text)
                  }
                }}
                placeholder="Ask a question"
                aria-label={t("Ask a question")}
                className="min-h-[68px] resize-none pr-12"
              />
              <Button type="submit" size="icon-sm" aria-label="Send" loading={!!asked} disabled={!text.trim()} className="absolute bottom-2.5 right-2">
                {!asked && <ArrowUp />}
              </Button>
            </div>
            <p className="mt-1.5 text-xs text-muted">{t("AI can make mistakes. It sees what your role can see and changes nothing until you press Confirm.")}</p>
          </form>
        </>
      )}
    </div>
  )
}


function UserBubble({ children }: { children: string }) {
  return <p className="ml-auto w-fit max-w-[85%] whitespace-pre-wrap break-words rounded-2xl rounded-br-md bg-primary px-3.5 py-2 text-sm text-primary-fg">{children}</p>
}

function Message({ message, onLeave, onAction }: { message: CopilotMessage; onLeave: () => void; onAction: (a: CopilotAction) => void }) {
  const t = useT()
  if (message.role === "user") return <UserBubble>{message.content}</UserBubble>
  return (
    <div className="max-w-[92%] space-y-2.5">
      <p className="w-fit whitespace-pre-wrap break-words rounded-2xl rounded-bl-md bg-surface-2 px-3.5 py-2 text-sm">{message.content}</p>
      {message.chatbot && <ChatbotDraft goal={message.chatbot.goal} onLeave={onLeave} />}
      {(message.actions ?? []).map((a) => (
        <CopilotActionCard key={a.id} action={a} onChange={onAction} />
      ))}
      {message.links.length > 0 && (
        <div className="flex flex-wrap gap-1.5">
          {message.links.map((l) => (
            <Link
              key={l.href}
              href={l.href}
              onClick={onLeave}
              className="inline-flex items-center gap-1 rounded-lg border border-border px-2.5 py-1 text-[13px] text-primary hover:border-primary/50 pointer-coarse:py-2.5"
            >
              {t(l.label)} <ArrowRight className="size-3.5" />
            </Link>
          ))}
        </div>
      )}
    </div>
  )
}

function ChatbotDraft({ goal, onLeave }: { goal: string; onLeave: () => void }) {
  const router = useRouter()
  const qc = useQueryClient()
  const t = useT()
  const [busy, setBusy] = useState(false)
  const create = async () => {
    setBusy(true)
    try {
      const flow = await aiApi.generateFlow({ goal })
      if (!flow.nodes?.length) throw new Error("The AI couldn't draft a flow from that. Try describing it differently.")
      const f = await importDraft({ name: flow.name || goal.slice(0, 60), description: flow.description || null }, generatedGraph(flow))
      qc.invalidateQueries({ queryKey: ["bot-flows"] })
      toast.success(t("Draft chatbot created. Review it before making it live."))
      onLeave()
      router.push(`/automations/chatbots/builder?id=${f.id}`)
    } catch (e) {
      toast.error(translate(errorMessage(e)))
    } finally {
      setBusy(false)
    }
  }
  return (
    <div className="rounded-xl border border-border p-3.5">
      <p className="flex items-center gap-2 text-sm font-medium">
        <Bot className="size-4 text-primary" /> {t("Suggested chatbot")}
      </p>
      <p className="mt-1.5 whitespace-pre-wrap break-words text-[13px] text-muted">{goal}</p>
      <Button size="sm" className="mt-3" loading={busy} onClick={() => void create()}>
        {busy ? "Creating, this can take a minute" : "Create as a draft"}
      </Button>
    </div>
  )
}

function Threads({ current, onOpen, onRemoved }: { current?: string; onOpen: (c: CopilotChat) => void; onRemoved: (id: string) => void }) {
  const t = useT()
  const list = useQuery({ queryKey: ["copilot-threads"], queryFn: copilotApi.threads })
  const open = useMutate((id: string) => copilotApi.thread(id), { onSuccess: onOpen })
  const remove = useMutate((id: string) => copilotApi.remove(id), { success: "Chat deleted", invalidate: [["copilot-threads"]], onSuccess: (_, id) => onRemoved(id) })
  if (list.isLoading) return <div className="space-y-2">{[0, 1, 2].map((i) => <Skeleton key={i} className="h-14" />)}</div>
  if (list.error) return <ErrorState error={list.error} onRetry={() => void list.refetch()} />
  if (!list.data?.length) return <EmptyState compact icon={<History />} title="No earlier chats" description="Questions you ask the assistant are kept here. Only you can see them." />
  return (
    <ul className="space-y-1">
      {list.data.map((c) => (
        <li key={c.id} className={cn("flex items-center gap-1 rounded-xl pr-1.5", c.id === current ? "bg-primary-soft" : "hover:bg-surface-2")}>
          <button className="min-w-0 flex-1 px-3 py-2 text-left" disabled={open.isPending} onClick={() => open.mutate(c.id)}>
            <span className="block truncate text-sm font-medium">{c.title}</span>
            <span className="text-xs text-muted">{timeAgo(c.last_message_at)}</span>
          </button>
          <Button
            variant="ghost"
            size="icon-sm"
            aria-label={t("Delete chat")}
            onClick={async () => {
              if (await confirm({ title: "Delete this chat?", confirmLabel: "Delete", danger: true })) remove.mutate(c.id)
            }}
          >
            <Trash2 />
          </Button>
        </li>
      ))}
    </ul>
  )
}
