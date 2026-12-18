"use client"

import { useEffect, useMemo, useRef, useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { AnimatePresence, motion } from "framer-motion"
import { BookImage, ClipboardList, FileText, Heading, Mail, Mic, Package, Paperclip, Plus, RefreshCw, SendHorizonal, Smile, Sparkles, TicketPercent, WandSparkles, X, Zap } from "lucide-react"
import { toast } from "sonner"
import { cannedResponsesApi, conversationsApi } from "@/api/inbox.api"
import { aiApi, type RewriteTone } from "@/api/automations.api"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { Menu } from "@/components/ui/menu"
import { Tabs } from "@/components/ui/tabs"
import { VoiceRecorder } from "@/components/inbox/voice-recorder"
import { EmailTemplatePicker } from "@/components/inbox/email-template-picker"
import { CHANNELS, type Channel } from "@/lib/channels"
import { errorMessage } from "@/lib/http"
import { cn } from "@/lib/utils"
import { AI_NOT_CONFIGURED, isAiUnavailable } from "@/hooks/use-ai-status"
import { useAiEnabled } from "@/hooks/use-ai-enabled"
import { fillCannedText, type CannedVariable } from "@/lib/canned-text"
import { AttachmentChip } from "@/components/shared/media-field"
import type { CannedResponse, Message, UploadedMedia } from "@/types/models"
import { useT } from "@/lib/i18n"

const TONES: { value: RewriteTone; label: string }[] = [
  { value: "professional", label: "More professional" },
  { value: "friendly", label: "Friendlier" },
  { value: "concise", label: "Shorter" },
  { value: "empathetic", label: "More understanding" },
]

/** Longest text WhatsApp shows under a file; longer text is sent after the file (matches CannedResponse::CAPTION_LIMIT). */
const CAPTION_LIMIT = 1024

const EMOJI = "😀 😂 😊 😍 🙏 👍 👏 🙌 🎉 🔥 ❤️ 💚 ✅ ❌ ⭐ 📦 🚚 💳 📞 📍 ⏰ 🛒 🎁 😉 🤝 👋 😅 🤔 😢 😎".split(" ")

export type ShareKind = "product" | "catalog" | "discount" | "form"

export function Composer({
  conversationId,
  contactName,
  variables,
  disabled,
  replyTo,
  onCancelReply,
  onSendText,
  onSendFile,
  onSendMedia,
  onOpenTemplates,
  onShare,
  insert,
  windowClosed,
  channel = "whatsapp",
}: {
  conversationId: string
  /** Fills {{name}}, {{phone}}, {{email}} and the other canned-response variables. */
  contactName: string
  variables?: Partial<Record<CannedVariable, string | null | undefined>>
  disabled?: boolean
  replyTo: Message | null
  onCancelReply: () => void
  /** extra.subject: email chats, a new thread with this subject. */
  onSendText: (text: string, extra?: { subject?: string }) => void
  onSendFile: (file: File) => Promise<void>
  /** A stored file (a canned response's) with an optional caption. */
  onSendMedia?: (media: UploadedMedia, caption?: string, extra?: { subject?: string }) => void
  onOpenTemplates: () => void
  onShare: (what: ShareKind) => void
  /** Text to add to the reply; a new object adds it again. */
  insert?: { text: string } | null
  windowClosed: boolean
  /** Templates, forms and the catalog exist only on WhatsApp. */
  channel?: Channel
}) {
  const other = channel !== "whatsapp"
  const isEmail = channel === "email"
  // Email: empty = answer in the thread ("Re: …"); a subject starts a new thread.
  const [subject, setSubject] = useState<string | null>(null)
  const [pickEmailTemplate, setPickEmailTemplate] = useState(false)
  const [text, setText] = useState(insert?.text ?? "")
  const [inserted, setInserted] = useState(insert)
  if (insert && insert !== inserted) {
    setInserted(insert)
    setText((t) => (t.trim() ? `${t.trimEnd()}\n${insert.text}` : insert.text))
  }
  // A canned response's file, waiting to be sent with the reply.
  const [staged, setStaged] = useState<UploadedMedia | null>(null)
  const [emoji, setEmoji] = useState(false)
  const [uploading, setUploading] = useState(false)
  const [suggesting, setSuggesting] = useState(false)
  const [rewriting, setRewriting] = useState(false)
  const [recording, setRecording] = useState(false)
  const [quick, setQuick] = useState(false)
  const t = useT()
  const [quickSearch, setQuickSearch] = useState("")
  const [quickTab, setQuickTab] = useState<"all" | "frequent">("all")
  // AI reply options waiting for the agent to pick one.
  const [options, setOptions] = useState<string[]>([])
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
  // Only the responses kept for this chat's channel (and those for every channel).
  const canned = useQuery({
    queryKey: ["canned-responses", "all", channel],
    queryFn: () => cannedResponsesApi.list({ per_page: 100, sort: "usage_count", order: "desc", channel }),
    enabled: slash !== null || quick,
  })
  const term = quick ? quickSearch.trim().toLowerCase() : slash
  const matches = useMemo(() => {
    if (term === null) return []
    // The API returns them most used first; "All" lists them by title.
    const items = canned.data?.items ?? []
    const pool = quickTab === "frequent" ? items.filter((c) => (c.usage_count ?? 0) > 0).slice(0, 10) : [...items].sort((a, b) => a.title.localeCompare(b.title))
    return pool.filter((c) => `${c.shortcut ?? ""} ${c.title} ${quick ? c.body : ""}`.toLowerCase().includes(term)).slice(0, quick ? 100 : 6)
  }, [term, quick, quickTab, canned.data])
  // From "/" the list opens only on a match, but stays open on the Frequent tab so the agent can switch back.
  const showQuick = quick || matches.length > 0 || (slash !== null && quickTab === "frequent" && (canned.data?.items.length ?? 0) > 0)

  const fillName = (c: CannedResponse) => fillCannedText(c.body, { ...variables, name: contactName })

  const closeQuick = () => {
    setQuick(false)
    setQuickSearch("")
  }

  /** The file first, with the text as its caption when it fits; otherwise the text follows on its own. */
  const sendWithMedia = (media: UploadedMedia, body: string, extra?: { subject?: string }) => {
    if (!onSendMedia) return
    const t = body.trim()
    if (t.length <= CAPTION_LIMIT) {
      onSendMedia(media, t || undefined, extra)
    } else {
      onSendMedia(media, undefined, extra)
      onSendText(t)
    }
  }

  const insertCanned = (c: CannedResponse) => {
    const body = fillName(c)
    // From the button the reply joins what's already typed; from "/" it replaces the shortcut.
    setText((t) => (quick && t.trim() ? `${t.trimEnd()}\n${body}` : body))
    if (c.media && onSendMedia) setStaged(c.media)
    closeQuick()
    requestAnimationFrame(resize)
    area.current?.focus()
    cannedResponsesApi.used(c.id).catch(() => undefined)
  }

  /** Sends the response straight away; a "/" shortcut typed in the box is cleared, other draft text is kept. */
  const sendCanned = (c: CannedResponse) => {
    if (c.media && onSendMedia) sendWithMedia(c.media, fillName(c))
    else onSendText(fillName(c))
    if (slash !== null) setText("")
    closeQuick()
    requestAnimationFrame(resize)
    cannedResponsesApi.used(c.id).catch(() => undefined)
  }

  const pickOption = (s: string) => {
    setText(s)
    setOptions([])
    requestAnimationFrame(resize)
    area.current?.focus()
  }

  const rewrite = async (tone: RewriteTone) => {
    const draft = text
    setRewriting(true)
    try {
      const r = await aiApi.rewrite({ text: draft, tone })
      setText(r.text)
      requestAnimationFrame(resize)
      toast.success(t("Draft rewritten"), { action: { label: t("Undo"), onClick: () => setText(draft) } })
    } catch (e) {
      if (isAiUnavailable(e)) toast.info(t(AI_NOT_CONFIGURED))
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
    if (!t && !staged) return
    const extra = isEmail && subject?.trim() ? { subject: subject.trim() } : undefined
    if (staged) sendWithMedia(staged, t, extra)
    else onSendText(t, extra)
    setStaged(null)
    setText("")
    setSubject(null)
    requestAnimationFrame(resize)
  }

  const suggest = async () => {
    setSuggesting(true)
    setOptions([])
    try {
      const r = await aiApi.suggestReply({ conversation_id: conversationId })
      const list = (r.suggestions?.length ? r.suggestions : [r.suggestion]).map((s) => s.trim()).filter(Boolean)
      if (!r.available) {
        toast.info(t(AI_NOT_CONFIGURED))
      } else if (!r.hasKnowledge) {
        toast.info(t("Add knowledge base entries or AI agent notes so the AI can draft replies."))
      } else if (!list.length) {
        toast.info(t("The AI couldn't draft a reply for this conversation yet."))
      } else if (list.length === 1) {
        pickOption(list[0])
      } else {
        setEmoji(false)
        closeQuick()
        setOptions(list)
      }
    } catch (e) {
      if (isAiUnavailable(e)) toast.info(t(AI_NOT_CONFIGURED))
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
            ? t("The 24-hour reply window has closed. {channel} lets you answer again when the customer writes.", { channel: CHANNELS[channel].label })
            : t("The 24-hour reply window has closed. Send an approved template to restart the conversation.")}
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
            <span className="flex-1 truncate text-muted">{t("Replying to:")} {replyTo.text ?? t("media")}</span>
            <button onClick={onCancelReply} aria-label={t("Cancel reply")}>
              <X className="size-3.5" />
            </button>
          </motion.div>
        )}
        {options.length > 0 && (
          <motion.div
            initial={{ opacity: 0, y: 6 }}
            animate={{ opacity: 1, y: 0 }}
            exit={{ opacity: 0 }}
            className="absolute bottom-full left-3 right-3 mb-2 scrollbar-thin max-h-80 overflow-y-auto rounded-xl border border-border bg-surface p-1 shadow-float"
          >
            <div className="flex items-center justify-between gap-2 px-2.5 py-1">
              <span className="text-[11px] text-muted">{t("Pick a suggested reply")}</span>
              <span className="flex items-center gap-0.5">
                <Button variant="ghost" size="icon-sm" aria-label="Suggest other replies" loading={suggesting} onClick={suggest}>
                  {!suggesting && <RefreshCw />}
                </Button>
                <Button variant="ghost" size="icon-sm" aria-label="Close suggestions" onClick={() => setOptions([])}>
                  <X />
                </Button>
              </span>
            </div>
            <ul>
              {options.map((s, i) => (
                <li key={i}>
                  <button onClick={() => pickOption(s)} className="flex w-full items-start gap-2 rounded-lg px-2.5 py-2 text-left hover:bg-surface-2">
                    <Sparkles className="mt-0.5 size-3.5 shrink-0 text-accent" />
                    <span className="line-clamp-4 whitespace-pre-line text-sm">{s}</span>
                  </button>
                </li>
              ))}
            </ul>
          </motion.div>
        )}
        {showQuick && options.length === 0 && (
          <motion.div
            initial={{ opacity: 0, y: 6 }}
            animate={{ opacity: 1, y: 0 }}
            exit={{ opacity: 0 }}
            className="absolute bottom-full left-3 right-3 mb-2 scrollbar-thin max-h-80 overflow-y-auto rounded-xl border border-border bg-surface p-1 shadow-float"
          >
            <div className="flex flex-wrap items-center gap-2 p-1">
              {quick ? (
                <Input
                  autoFocus
                  value={quickSearch}
                  onChange={(e) => setQuickSearch(e.target.value)}
                  onKeyDown={(e) => e.key === "Escape" && closeQuick()}
                  placeholder="Search canned responses"
                  aria-label="Search canned responses"
                  className="h-9 min-w-40 flex-1"
                />
              ) : (
                <span className="flex-1 px-1.5 text-[11px] text-muted">{t("Canned responses")}</span>
              )}
              <Tabs
                size="sm"
                value={quickTab}
                onChange={setQuickTab}
                items={[
                  { value: "all", label: "All" },
                  { value: "frequent", label: "Frequent" },
                ]}
              />
            </div>
            <ul>
              {!canned.isLoading && matches.length === 0 && (
                <li className="px-2.5 py-4 text-center text-sm text-muted">
                  {t(quickTab === "frequent" && !term ? "Responses your team uses show up here." : "No canned responses match.")}
                </li>
              )}
              {matches.map((c) => (
                <li key={c.id} className="group flex items-start gap-1 rounded-lg hover:bg-surface-2">
                  <button onClick={() => insertCanned(c)} title={t("Add to the reply")} className="flex min-w-0 flex-1 items-start gap-2 px-2.5 py-2 text-left">
                    <Zap className="mt-0.5 size-3.5 shrink-0 text-accent" />
                    <span className="min-w-0">
                      <span className="block text-sm font-medium">
                        {c.title} {c.shortcut && <span className="text-xs text-muted">/{c.shortcut}</span>}
                        {quickTab === "frequent" && !!c.usage_count && <span className="ml-1.5 text-xs font-normal text-muted">used {c.usage_count}×</span>}
                      </span>
                      <span className="flex items-center gap-1 text-xs text-muted">
                        {c.media && <Paperclip className="size-3 shrink-0" aria-label={t("Has a file")} />}
                        <span className="truncate">{c.body}</span>
                      </span>
                    </span>
                  </button>
                  <Button
                    variant="ghost"
                    size="sm"
                    disabled={disabled}
                    onClick={() => sendCanned(c)}
                    aria-label={t("Send {name} now", { name: c.title })}
                    className="m-1 shrink-0 opacity-70 group-hover:opacity-100"
                  >
                    <SendHorizonal /> Send now
                  </Button>
                </li>
              ))}
            </ul>
          </motion.div>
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
      {isEmail && subject !== null && (
        <div className="mb-2 flex items-center gap-2">
          <Input
            autoFocus
            value={subject}
            maxLength={255}
            onChange={(e) => setSubject(e.target.value)}
            placeholder="Subject of a new email thread"
            aria-label="Subject"
            className="h-9 flex-1"
          />
          <Button variant="ghost" size="icon-sm" aria-label="Answer in the thread instead" onClick={() => setSubject(null)}>
            <X />
          </Button>
        </div>
      )}
      {staged && (
        <div className="mb-2 flex items-center gap-2">
          <AttachmentChip media={staged} onRemove={() => setStaged(null)} />
          <span className="text-xs text-muted">{t("Sent with your reply")}</span>
        </div>
      )}
      {pickEmailTemplate && <EmailTemplatePicker conversationId={conversationId} onClose={() => setPickEmailTemplate(false)} />}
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
            ...(isEmail
              ? [
                  { label: "Email template", icon: <Mail />, onSelect: () => setPickEmailTemplate(true) },
                  { label: "New subject", icon: <Heading />, onSelect: () => setSubject("") },
                ]
              : []),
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
          placeholder={t("Write a reply. Type / for canned responses")}
          aria-label={t("Message")}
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
          {text.trim() || staged ? (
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
