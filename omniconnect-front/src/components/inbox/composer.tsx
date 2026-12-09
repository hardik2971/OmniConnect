"use client"

import { useMemo, useRef, useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { AnimatePresence, motion } from "framer-motion"
import { FileText, Paperclip, SendHorizonal, Smile, Sparkles, X, Zap } from "lucide-react"
import { toast } from "sonner"
import { cannedResponsesApi, conversationsApi } from "@/api/inbox.api"
import { aiApi } from "@/api/automations.api"
import { Button } from "@/components/ui/button"
import { errorMessage } from "@/lib/http"
import { cn } from "@/lib/utils"
import { AI_NOT_CONFIGURED, isAiUnavailable } from "@/hooks/use-ai-status"
import { useAiEnabled } from "@/hooks/use-ai-enabled"
import type { Message } from "@/types/models"

const EMOJI = "😀 😂 😊 😍 🙏 👍 👏 🙌 🎉 🔥 ❤️ 💚 ✅ ❌ ⭐ 📦 🚚 💳 📞 📍 ⏰ 🛒 🎁 😉 🤝 👋 😅 🤔 😢 😎".split(" ")

export function Composer({
  conversationId,
  disabled,
  replyTo,
  onCancelReply,
  onSendText,
  onSendFile,
  onOpenTemplates,
  windowClosed,
}: {
  conversationId: string
  disabled?: boolean
  replyTo: Message | null
  onCancelReply: () => void
  onSendText: (text: string) => void
  onSendFile: (file: File) => Promise<void>
  onOpenTemplates: () => void
  windowClosed: boolean
}) {
  const [text, setText] = useState("")
  const [emoji, setEmoji] = useState(false)
  const [uploading, setUploading] = useState(false)
  const [suggesting, setSuggesting] = useState(false)
  // Hidden when no AI provider is configured on the server (from /auth/me features).
  const aiEnabled = useAiEnabled()
  const fileRef = useRef<HTMLInputElement>(null)
  const area = useRef<HTMLTextAreaElement>(null)
  const lastTypingPing = useRef(0)

  /** Tells teammates (and, when enabled in inbox settings, the customer) that this agent is typing. At most every 4s. */
  const pingTyping = (value: string) => {
    if (!value.trim() || value.startsWith("/") || windowClosed) return
    const now = Date.now()
    if (now - lastTypingPing.current < 4000) return
    lastTypingPing.current = now
    conversationsApi.typing(conversationId).catch(() => undefined)
  }

  const slash = text.startsWith("/") ? text.slice(1).toLowerCase() : null
  const canned = useQuery({ queryKey: ["canned-responses", "all"], queryFn: () => cannedResponsesApi.list({ per_page: 100 }), enabled: slash !== null })
  const matches = useMemo(
    () =>
      slash === null
        ? []
        : (canned.data?.items ?? [])
            .filter((c) => `${c.shortcut ?? ""} ${c.title}`.toLowerCase().includes(slash))
            .slice(0, 6),
    [slash, canned.data],
  )

  const resize = () => {
    const el = area.current
    if (!el) return
    el.style.height = "auto"
    el.style.height = `${Math.min(el.scrollHeight, 180)}px`
  }

  const send = () => {
    const t = text.trim()
    if (!t) return
    onSendText(t)
    setText("")
    requestAnimationFrame(resize)
  }

  const suggest = async () => {
    setSuggesting(true)
    try {
      const r = await aiApi.suggestReply({ conversation_id: conversationId })
      if (!r.available) {
        toast.info(AI_NOT_CONFIGURED)
      } else if (!r.hasKnowledge) {
        toast.info("Add knowledge base entries or AI agent notes so the AI can draft replies.")
      } else if (!r.suggestion.trim()) {
        toast.info("The AI couldn't draft a reply for this conversation yet.")
      } else {
        setText(r.suggestion)
        requestAnimationFrame(resize)
      }
    } catch (e) {
      if (isAiUnavailable(e)) toast.info(AI_NOT_CONFIGURED)
      else toast.error(errorMessage(e))
    } finally {
      setSuggesting(false)
    }
  }

  if (windowClosed)
    return (
      <div className="flex flex-col items-center gap-2 border-t border-border bg-surface px-4 py-4 text-center sm:flex-row sm:text-left">
        <p className="flex-1 text-sm text-muted">
          The 24-hour reply window has closed. Send an approved template to restart the conversation.
        </p>
        <Button onClick={onOpenTemplates}>
          <FileText /> Send template
        </Button>
      </div>
    )

  return (
    <div className="relative border-t border-border bg-surface px-3 py-3">
      <AnimatePresence>
        {replyTo && (
          <motion.div
            initial={{ height: 0, opacity: 0 }}
            animate={{ height: "auto", opacity: 1 }}
            exit={{ height: 0, opacity: 0 }}
            className="mb-2 flex items-center gap-2 overflow-hidden rounded-lg border-l-2 border-primary bg-surface-2 px-3 py-1.5 text-xs"
          >
            <span className="flex-1 truncate text-muted">Replying to: {replyTo.text ?? "media"}</span>
            <button onClick={onCancelReply} aria-label="Cancel reply">
              <X className="size-3.5" />
            </button>
          </motion.div>
        )}
        {matches.length > 0 && (
          <motion.ul
            initial={{ opacity: 0, y: 6 }}
            animate={{ opacity: 1, y: 0 }}
            exit={{ opacity: 0 }}
            className="absolute bottom-full left-3 right-3 mb-2 rounded-xl border border-border bg-surface p-1 shadow-float"
          >
            <li className="px-2.5 py-1 text-[11px] text-muted">Canned responses</li>
            {matches.map((c) => (
              <li key={c.id}>
                <button
                  onClick={() => {
                    setText(c.body)
                    requestAnimationFrame(resize)
                    area.current?.focus()
                  }}
                  className="flex w-full items-start gap-2 rounded-lg px-2.5 py-2 text-left hover:bg-surface-2"
                >
                  <Zap className="mt-0.5 size-3.5 text-accent" />
                  <span className="min-w-0">
                    <span className="block text-sm font-medium">
                      {c.title} {c.shortcut && <span className="text-xs text-muted">/{c.shortcut}</span>}
                    </span>
                    <span className="block truncate text-xs text-muted">{c.body}</span>
                  </span>
                </button>
              </li>
            ))}
          </motion.ul>
        )}
        {emoji && (
          <motion.div
            initial={{ opacity: 0, scale: 0.95, y: 6 }}
            animate={{ opacity: 1, scale: 1, y: 0 }}
            exit={{ opacity: 0, scale: 0.95 }}
            className="absolute bottom-full left-3 mb-2 grid w-72 grid-cols-8 gap-1 rounded-xl border border-border bg-surface p-2 shadow-float"
          >
            {EMOJI.map((e) => (
              <button
                key={e}
                className="rounded-md p-1 text-lg transition-transform hover:scale-125 hover:bg-surface-2"
                onClick={() => {
                  setText((t) => t + e)
                  area.current?.focus()
                }}
              >
                {e}
              </button>
            ))}
          </motion.div>
        )}
      </AnimatePresence>
      <div className="flex items-end gap-1.5 rounded-2xl border border-border bg-bg/60 p-1.5 focus-within:border-primary/60">
        <Button variant="ghost" size="icon-sm" aria-label="Emoji" onClick={() => setEmoji((v) => !v)}>
          <Smile />
        </Button>
        <Button variant="ghost" size="icon-sm" aria-label="Attach a file" loading={uploading} onClick={() => fileRef.current?.click()}>
          {!uploading && <Paperclip />}
        </Button>
        <input
          ref={fileRef}
          type="file"
          hidden
          accept="image/*,video/*,audio/*,application/pdf,.doc,.docx,.xls,.xlsx,.csv,.txt"
          onChange={async (e) => {
            const f = e.target.files?.[0]
            e.target.value = ""
            if (!f) return
            setUploading(true)
            try {
              await onSendFile(f)
            } finally {
              setUploading(false)
            }
          }}
        />
        <Button variant="ghost" size="icon-sm" aria-label="Send a template" onClick={onOpenTemplates}>
          <FileText />
        </Button>
        <textarea
          ref={area}
          rows={1}
          value={text}
          disabled={disabled}
          onChange={(e) => {
            setText(e.target.value)
            resize()
            pingTyping(e.target.value)
          }}
          onKeyDown={(e) => {
            if (e.key === "Enter" && !e.shiftKey && !matches.length) {
              e.preventDefault()
              send()
            }
          }}
          placeholder="Write a reply. Type / for canned responses"
          aria-label="Message"
          className="scrollbar-thin max-h-[180px] min-h-9 min-w-0 flex-1 resize-none bg-transparent px-2 py-2 text-sm outline-none placeholder:truncate placeholder:text-muted/70"
        />
        {aiEnabled && (
          <Button variant="ghost" size="icon-sm" aria-label="Suggest a reply with AI" loading={suggesting} onClick={suggest} className="text-accent">
            {!suggesting && <Sparkles />}
          </Button>
        )}
        <motion.div whileTap={{ scale: 0.9 }}>
          <Button size="icon-sm" aria-label="Send" disabled={!text.trim()} onClick={send} className={cn("rounded-xl", text.trim() && "shadow-lift")}>
            <SendHorizonal />
          </Button>
        </motion.div>
      </div>
    </div>
  )
}
