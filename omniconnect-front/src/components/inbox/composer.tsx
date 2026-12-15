"use client"

import { useEffect, useMemo, useRef, useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { AnimatePresence, motion } from "framer-motion"
import { BookImage, ClipboardList, FileText, Mic, Package, Paperclip, Plus, SendHorizonal, Smile, Sparkles, TicketPercent, WandSparkles, X, Zap } from "lucide-react"
import { toast } from "sonner"
import { cannedResponsesApi, conversationsApi } from "@/api/inbox.api"
import { aiApi, type RewriteTone } from "@/api/automations.api"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { Menu } from "@/components/ui/menu"
import { VoiceRecorder } from "@/components/inbox/voice-recorder"
import { CHANNELS, type Channel } from "@/lib/channels"
import { errorMessage } from "@/lib/http"
import { cn } from "@/lib/utils"
import { AI_NOT_CONFIGURED, isAiUnavailable } from "@/hooks/use-ai-status"
import { useAiEnabled } from "@/hooks/use-ai-enabled"
import type { CannedResponse, Message } from "@/types/models"

const TONES: { value: RewriteTone; label: string }[] = [
  { value: "professional", label: "More professional" },
  { value: "friendly", label: "Friendlier" },
  { value: "concise", label: "Shorter" },
  { value: "empathetic", label: "More understanding" },
]

const EMOJI = "😀 😂 😊 😍 🙏 👍 👏 🙌 🎉 🔥 ❤️ 💚 ✅ ❌ ⭐ 📦 🚚 💳 📞 📍 ⏰ 🛒 🎁 😉 🤝 👋 😅 🤔 😢 😎".split(" ")

export type ShareKind = "product" | "catalog" | "discount" | "form"

export function Composer({
  conversationId,
  contactName,
  disabled,
  replyTo,
  onCancelReply,
  onSendText,
  onSendFile,
  onOpenTemplates,
  onShare,
  insert,
  windowClosed,
  channel = "whatsapp",
}: {
  conversationId: string
  /** Fills {{name}} in canned responses. */
  contactName: string
  disabled?: boolean
  replyTo: Message | null
  onCancelReply: () => void
  onSendText: (text: string) => void
  onSendFile: (file: File) => Promise<void>
  onOpenTemplates: () => void
  onShare: (what: ShareKind) => void
  /** Text to add to the reply; a new object adds it again. */
  insert?: { text: string } | null
  windowClosed: boolean
  /** Templates, forms and the catalog exist only on WhatsApp. */
  channel?: Channel
}) {
  const other = channel !== "whatsapp"
  const [text, setText] = useState(insert?.text ?? "")
  const [inserted, setInserted] = useState(insert)
  if (insert && insert !== inserted) {
    setInserted(insert)
    setText((t) => (t.trim() ? `${t.trimEnd()}\n${insert.text}` : insert.text))
  }
  const [emoji, setEmoji] = useState(false)
  const [uploading, setUploading] = useState(false)
  const [suggesting, setSuggesting] = useState(false)
  const [rewriting, setRewriting] = useState(false)
  const [recording, setRecording] = useState(false)
  const [quick, setQuick] = useState(false)
  const [quickSearch, setQuickSearch] = useState("")
  // Hidden when no AI provider is configured on the server (from /auth/me features).
  const aiEnabled = useAiEnabled()
  const fileRef = useRef<HTMLInputElement>(null)
  const area = useRef<HTMLTextAreaElement>(null)
  const lastTypingPing = useRef(-4000)

  /** Tells teammates (and, when enabled in inbox settings, the customer) that this agent is typing. At most every 4s. */
  const pingTyping = (value: string, now: number) => {
    if (!value.trim() || value.startsWith("/") || windowClosed) return
    if (now - lastTypingPing.current < 4000) return
    lastTypingPing.current = now
    conversationsApi.typing(conversationId).catch(() => undefined)
  }

  const slash = text.startsWith("/") ? text.slice(1).toLowerCase() : null
  const canned = useQuery({ queryKey: ["canned-responses", "all"], queryFn: () => cannedResponsesApi.list({ per_page: 100, sort: "usage_count", order: "desc" }), enabled: slash !== null || quick })
  const term = quick ? quickSearch.trim().toLowerCase() : slash
  const matches = useMemo(
    () =>
      term === null
        ? []
        : (canned.data?.items ?? [])
            .filter((c) => `${c.shortcut ?? ""} ${c.title} ${quick ? c.body : ""}`.toLowerCase().includes(term))
            .slice(0, quick ? 100 : 6),
    [term, quick, canned.data],
  )

  const insertCanned = (c: CannedResponse) => {
    const body = c.body.replace(/\{\{\s*name\s*\}\}/gi, contactName)
    // From the button the reply joins what's already typed; from "/" it replaces the shortcut.
    setText((t) => (quick && t.trim() ? `${t.trimEnd()}\n${body}` : body))
    setQuick(false)
    setQuickSearch("")
    requestAnimationFrame(resize)
    area.current?.focus()
    cannedResponsesApi.used(c.id).catch(() => undefined)
  }

  const rewrite = async (tone: RewriteTone) => {
    const draft = text
    setRewriting(true)
    try {
      const r = await aiApi.rewrite({ text: draft, tone })
      setText(r.text)
      requestAnimationFrame(resize)
      toast.success("Draft rewritten", { action: { label: "Undo", onClick: () => setText(draft) } })
    } catch (e) {
      if (isAiUnavailable(e)) toast.info(AI_NOT_CONFIGURED)
      else toast.error(errorMessage(e))
    } finally {
      setRewriting(false)
    }
  }

  const resize = () => {
    const el = area.current
    if (!el) return
    el.style.height = "auto"
    el.style.height = `${Math.min(el.scrollHeight, 180)}px`
  }

  // The box grows with text put into it from a dialog.
  useEffect(() => {
    if (!insert) return
    resize()
    area.current?.focus()
  }, [insert])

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
          {other
            ? `The 24-hour reply window has closed. ${CHANNELS[channel].label} lets you answer again when the customer writes.`
            : "The 24-hour reply window has closed. Send an approved template to restart the conversation."}
        </p>
        {!other && (
          <Button onClick={onOpenTemplates}>
            <FileText /> Send template
          </Button>
        )}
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
        {(matches.length > 0 || quick) && (
          <motion.ul
            initial={{ opacity: 0, y: 6 }}
            animate={{ opacity: 1, y: 0 }}
            exit={{ opacity: 0 }}
            className="absolute bottom-full left-3 right-3 mb-2 scrollbar-thin max-h-72 overflow-y-auto rounded-xl border border-border bg-surface p-1 shadow-float"
          >
            {quick ? (
              <li className="p-1">
                <Input
                  autoFocus
                  value={quickSearch}
                  onChange={(e) => setQuickSearch(e.target.value)}
                  onKeyDown={(e) => e.key === "Escape" && setQuick(false)}
                  placeholder="Search canned responses"
                  aria-label="Search canned responses"
                  className="h-9"
                />
              </li>
            ) : (
              <li className="px-2.5 py-1 text-[11px] text-muted">Canned responses</li>
            )}
            {quick && !canned.isLoading && matches.length === 0 && <li className="px-2.5 py-4 text-center text-sm text-muted">No canned responses match.</li>}
            {matches.map((c) => (
              <li key={c.id}>
                <button
                  onClick={() => insertCanned(c)}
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
      {recording && <VoiceRecorder onClose={() => setRecording(false)} onSend={onSendFile} />}
      <div className={cn("flex items-end gap-1.5 rounded-2xl border border-border bg-bg/60 p-1.5 focus-within:border-primary/60", recording && "hidden")}>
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
        <Menu
          portal
          align="start"
          trigger={(p) => (
            <Button variant="ghost" size="icon-sm" aria-label={other ? "Send a product or discount" : "Send a template, product, discount or form"} disabled={disabled} {...p}>
              <Plus />
            </Button>
          )}
          items={[
            ...(other ? [] : [{ label: "Template", icon: <FileText />, onSelect: onOpenTemplates }]),
            { label: "Product", icon: <Package />, onSelect: () => onShare("product") },
            ...(other ? [] : [{ label: "WhatsApp catalog", icon: <BookImage />, onSelect: () => onShare("catalog") }]),
            { label: "Discount code", icon: <TicketPercent />, onSelect: () => onShare("discount") },
            ...(other ? [] : [{ label: "Form", icon: <ClipboardList />, onSelect: () => onShare("form") }]),
          ]}
        />
        <Button
          variant="ghost"
          size="icon-sm"
          aria-label="Canned responses"
          aria-expanded={quick}
          onClick={() => {
            setEmoji(false)
            setQuick((v) => !v)
          }}
        >
          <Zap />
        </Button>
        <textarea
          ref={area}
          rows={1}
          value={text}
          disabled={disabled}
          onChange={(e) => {
            setText(e.target.value)
            resize()
            pingTyping(e.target.value, e.timeStamp)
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
        {aiEnabled && text.trim() && slash === null && (
          <Menu
            portal
            trigger={(p) => (
              <Button variant="ghost" size="icon-sm" aria-label="Change the tone with AI" loading={rewriting} className="text-accent" {...p}>
                {!rewriting && <WandSparkles />}
              </Button>
            )}
            items={TONES.map((t) => ({ label: t.label, onSelect: () => void rewrite(t.value) }))}
          />
        )}
        {aiEnabled && (
          <Button variant="ghost" size="icon-sm" aria-label="Suggest a reply with AI" loading={suggesting} onClick={suggest} className="text-accent">
            {!suggesting && <Sparkles />}
          </Button>
        )}
        <motion.div whileTap={{ scale: 0.9 }}>
          {text.trim() ? (
            <Button size="icon-sm" aria-label="Send" onClick={send} className="rounded-xl shadow-lift">
              <SendHorizonal />
            </Button>
          ) : (
            <Button size="icon-sm" aria-label="Record a voice note" disabled={disabled} onClick={() => setRecording(true)} className="rounded-xl">
              <Mic />
            </Button>
          )}
        </motion.div>
      </div>
    </div>
  )
}
