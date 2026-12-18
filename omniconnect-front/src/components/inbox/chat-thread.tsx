"use client"

import { Fragment, useEffect, useLayoutEffect, useMemo, useRef, useState } from "react"
import { useInfiniteQuery, useQueryClient, type InfiniteData } from "@tanstack/react-query"
import { AnimatePresence, motion } from "framer-motion"
import {
  ArrowLeft, Ban, Bot, CheckCircle2, Download, Mail, MoreVertical, PanelRight, Phone, PhoneOutgoing, Pin, PinOff, Star, Trash2,
} from "lucide-react"
import { toast } from "sonner"
import { conversationsApi, messagesApi, uploadsApi, type SendMessageBody } from "@/api/inbox.api"
import { Avatar } from "@/components/ui/avatar"
import { Button } from "@/components/ui/button"
import { Menu } from "@/components/ui/menu"
import { Select } from "@/components/ui/input"
import { SkeletonRows } from "@/components/ui/skeleton"
import { confirm } from "@/components/shared/confirm"
import { ErrorState } from "@/components/shared/states"
import { useCallManager } from "@/components/calling/call-provider"
import { ClickToCallDialog, useCanPhoneCall } from "@/components/calling/click-to-call-dialog"
import { MessageBubble } from "@/components/inbox/message-bubble"
import { Composer, type ShareKind } from "@/components/inbox/composer"
import { SendCatalogDialog, SendDiscountDialog, SendFormDialog, SendProductDialog } from "@/components/inbox/share-dialogs"
import { TemplatePicker } from "@/components/inbox/template-picker"
import { contactName, contactPhone, dayLabel, mergeMessages, windowOpen } from "@/components/inbox/inbox-utils"
import { useMutate } from "@/hooks/use-mutate"
import { CHANNELS, channelOf } from "@/lib/channels"
import { errorMessage } from "@/lib/http"
import { canAccess } from "@/lib/rbac"
import { cn, downloadBlob, uid } from "@/lib/utils"
import { onRealtime } from "@/providers/realtime"
import { useAuthStore } from "@/store/auth-store"
import { useT } from "@/lib/i18n"
import type { Paginated } from "@/types/api"
import type { Conversation, Message, UploadedMedia } from "@/types/models"

type Pages = InfiniteData<Paginated<Message>, number>

export function ChatThread({
  conversation,
  onBack,
  onTogglePanel,
}: {
  conversation: Conversation
  onBack: () => void
  onTogglePanel: () => void
}) {
  const id = conversation.id
  const qc = useQueryClient()
  const user = useAuthStore((s) => s.user)
  const business = useAuthStore((s) => s.business)
  const userId = user?.id
  const [pending, setPending] = useState<Message[]>([])
  const [replyTo, setReplyTo] = useState<Message | null>(null)
  const [templatesOpen, setTemplatesOpen] = useState(false)
  const t = useT()
  /** Teammate currently typing in this chat (WhatsApp sends no customer typing events). */
  const [typingName, setTypingName] = useState<string | null>(null)
  const typing = typingName !== null
  const scroller = useRef<HTMLDivElement>(null)
  const stickToBottom = useRef(true)

  const q = useInfiniteQuery({
    queryKey: ["messages", id],
    queryFn: ({ pageParam }) => messagesApi.list(id, { page: pageParam, per_page: 40 }),
    initialPageParam: 1,
    getNextPageParam: (last) => (last.pagination.page < last.pagination.total_pages ? last.pagination.page + 1 : undefined),
  })

  const messages = useMemo(() => mergeMessages(q.data?.pages.map((p) => p.items) ?? [], pending), [q.data, pending])
  const lastId = messages[messages.length - 1]?.id

  // Mark read when the newest message changes.
  useEffect(() => {
    if (lastId && conversation.unread_count > 0 && !lastId.startsWith("tmp-")) {
      conversationsApi
        .read(id, lastId)
        .then(() => {
          qc.invalidateQueries({ queryKey: ["conversations"] })
          qc.invalidateQueries({ queryKey: ["inbox-summary"] })
        })
        .catch(() => undefined)
    }
  }, [lastId, id, conversation.unread_count, qc])

  // Realtime: refetch on new messages, update ticks, show typing. Events carry ids only (the workspace channel
  // also reaches teammates limited to other channels), so the thread is reloaded through the API.
  useEffect(() => {
    const add = onRealtime("message.created", (p) => {
      if ((p as { conversation_id?: string })?.conversation_id !== id) return
      qc.invalidateQueries({ queryKey: ["messages", id] })
    })
    const status = onRealtime("message.status", (p) => {
      const s = p as { message_id?: string; conversation_id?: string; status?: Message["status"] }
      if (s.conversation_id !== id) return
      // Delivery ticks carry the new status; reaction / pin changes carry none, so reload the thread.
      if (!s.status) {
        qc.invalidateQueries({ queryKey: ["messages", id] })
        return
      }
      qc.setQueryData<Pages>(["messages", id], (old) =>
        old
          ? {
              ...old,
              pages: old.pages.map((pg) => ({
                ...pg,
                items: pg.items.map((x) => (x.id === s.message_id ? { ...x, status: s.status ?? x.status } : x)),
              })),
            }
          : old,
      )
    })
    let t: ReturnType<typeof setTimeout> | undefined
    const typingOff = onRealtime("typing", (p) => {
      const e = p as { conversation_id?: string; user_id?: string; user_name?: string; is_typing?: boolean }
      if (e.conversation_id !== id || (e.user_id && e.user_id === userId)) return
      clearTimeout(t)
      if (e.is_typing === false) return setTypingName(null)
      setTypingName(e.user_name || "A teammate")
      t = setTimeout(() => setTypingName(null), 6000)
    })
    return () => {
      add()
      status()
      typingOff()
      clearTimeout(t)
    }
  }, [id, qc, userId])

  // Keep pinned to the bottom unless the agent scrolled up to read history.
  useLayoutEffect(() => {
    const el = scroller.current
    if (el && stickToBottom.current) el.scrollTop = el.scrollHeight
  }, [messages.length, typing])

  const sendBody = async (body: SendMessageBody, optimistic: Message) => {
    setPending((p) => [...p, optimistic])
    try {
      const saved = await messagesApi.send(id, body)
      qc.setQueryData<Pages>(["messages", id], (old) => {
        if (!old) return old
        const [first, ...rest] = old.pages
        return { ...old, pages: [{ ...first, items: [...first.items.filter((x) => x.id !== saved.id), { ...saved, client_message_id: optimistic.client_message_id }] }, ...rest] }
      })
      setPending((p) => p.filter((x) => x.id !== optimistic.id))
      qc.invalidateQueries({ queryKey: ["conversations"] })
      qc.invalidateQueries({ queryKey: ["conversation", id] }) // replying assigns the chat to the sender
    } catch (e) {
      setPending((p) => p.map((x) => (x.id === optimistic.id ? { ...x, status: "failed", error: { code: "send", message: errorMessage(e) } } : x)))
    }
  }

  const base = (type: Message["type"], text: string | null): Message => {
    const cid = uid()
    return {
      id: `tmp-${cid}`,
      client_message_id: cid,
      conversation_id: id,
      direction: "out",
      type,
      text,
      status: "queued",
      created_at: new Date().toISOString(),
      sender: { id: user?.id ?? "", name: user?.name ?? "You", type: "agent" },
      reply_to: replyTo ? { id: replyTo.id, text: replyTo.text, type: replyTo.type } : null,
    }
  }

  const sendText = (text: string, extra?: { subject?: string }) => {
    const m = base("text", text)
    stickToBottom.current = true
    void sendBody({ type: "text", text, reply_to_id: replyTo?.id ?? null, client_message_id: m.client_message_id!, ...(extra?.subject ? { subject: extra.subject } : {}) }, m)
    setReplyTo(null)
  }

  const sendFile = async (file: File) => {
    try {
      const up = await uploadsApi.upload(file, "inbox")
      const kind = file.type.startsWith("image/") ? "image" : file.type.startsWith("video/") ? "video" : file.type.startsWith("audio/") ? "audio" : "document"
      const m = { ...base(kind, null), media: { url: up.url, mime_type: file.type, file_name: file.name } }
      stickToBottom.current = true
      await sendBody({ type: kind, media: { url: up.url, mime_type: file.type, file_name: file.name }, client_message_id: m.client_message_id! }, m)
    } catch (e) {
      toast.error(errorMessage(e))
    }
  }

  /** A file already stored (a canned response's), with an optional caption. */
  const sendMedia = (media: UploadedMedia, caption?: string, extra?: { subject?: string }) => {
    const kind = media.media_type === "image" || media.media_type === "video" || media.media_type === "audio" ? media.media_type : "document"
    const file = { url: media.url, mime_type: media.mime_type ?? undefined, file_name: media.file_name ?? undefined }
    const m = { ...base(kind, caption ?? null), media: { ...file, caption: caption ?? null } }
    stickToBottom.current = true
    void sendBody(
      {
        type: kind,
        media: { id: media.id, ...file, ...(caption ? { caption } : {}) },
        reply_to_id: replyTo?.id ?? null,
        client_message_id: m.client_message_id!,
        ...(extra?.subject ? { subject: extra.subject } : {}),
      },
      m,
    )
    setReplyTo(null)
  }

  const retry = async (m: Message) => {
    if (m.id.startsWith("tmp-")) {
      setPending((p) => p.filter((x) => x.id !== m.id))
      if (m.text) sendText(m.text)
      return
    }
    try {
      await messagesApi.retry(id, m.id)
      qc.invalidateQueries({ queryKey: ["messages", id] })
    } catch (e) {
      toast.error(errorMessage(e))
    }
  }

  const [sharing, setSharing] = useState<ShareKind | null>(null)
  const [insert, setInsert] = useState<{ text: string } | null>(null)
  const onInsert = (text: string) => {
    setSharing(null)
    setInsert({ text })
  }
  const onShared = (m: Message) => {
    setSharing(null)
    stickToBottom.current = true
    qc.invalidateQueries({ queryKey: ["messages", id] })
    qc.invalidateQueries({ queryKey: ["conversations"] })
    if (m.status === "failed") toast.error(m.error?.message ?? t("WhatsApp rejected the message."))
  }

  const invalidateConv = [["conversations"], ["inbox-summary"], ["conversation", id]]
  const patch = useMutate((b: Parameters<typeof conversationsApi.update>[1]) => conversationsApi.update(id, b), { invalidate: invalidateConv })
  const action = useMutate((fn: () => Promise<unknown>) => fn(), { invalidate: invalidateConv })
  const channel = channelOf(conversation)
  const ChannelIcon = CHANNELS[channel].icon
  // Templates, forms, the catalog, reactions and calls exist on WhatsApp only.
  const other = channel !== "whatsapp"
  // Deleting is for owners and administrators, the roles that can also open the workspace settings.
  const canDelete = canAccess(useAuthStore((s) => s.roles), "settings")
  const remove = useMutate(() => conversationsApi.remove(id), {
    success: "Chat deleted",
    invalidate: [["conversations"], ["inbox-summary"]],
    onSuccess: onBack,
  })
  const calls = useCallManager()
  // Exotel click-to-call: the member's own phone rings, then the customer's.
  const canPhoneCall = useCanPhoneCall() && !!contactPhone(conversation)
  const [phoneCalling, setPhoneCalling] = useState(false)
  const pin = useMutate((m: Message) => (m.pin ? messagesApi.unpin(id, m.id) : messagesApi.pin(id, m.id)), {
    success: "Pin updated",
    invalidate: [["messages", id]],
  })
  const replaceMessage = (m: Message) =>
    qc.setQueryData<Pages>(["messages", id], (old) =>
      old ? { ...old, pages: old.pages.map((pg) => ({ ...pg, items: pg.items.map((x) => (x.id === m.id ? { ...x, ...m } : x)) })) } : old,
    )
  const react = useMutate((v: { m: Message; emoji: string }) => messagesApi.react(id, v.m.id, v.emoji), {
    onSuccess: (saved) => saved?.id && replaceMessage(saved),
  })

  const windowClosed = !windowOpen(conversation)

  return (
    <div className="flex h-full min-h-0 flex-col">
      <header className="flex items-center gap-2 border-b border-border bg-surface px-3 py-2.5 sm:gap-3">
        <Button variant="ghost" size="icon-sm" className="md:hidden" onClick={onBack} aria-label="Back to conversations">
          <ArrowLeft />
        </Button>
        <Avatar name={contactName(conversation)} size={38} />
        <div className="min-w-0 flex-1">
          <p className="truncate text-sm font-semibold">{contactName(conversation)}</p>
          <p className="truncate text-xs text-muted">
            {typing ? (
              <span className="text-primary">{t("{name} is typing a reply…", { name: typingName ?? "" })}</span>
            ) : other ? (
              <>
                <ChannelIcon className="mr-1 inline size-3" />
                {CHANNELS[channel].label}
                {channel === "sms" && contactPhone(conversation) ? ` ${contactPhone(conversation)}` : ""}
              </>
            ) : (
              contactPhone(conversation)
            )}
            {conversation.assignee_name && !typing && <> &nbsp;{t("Assigned to {name}", { name: conversation.assignee_name })}</>}
          </p>
        </div>
        <Select
          aria-label={t("Conversation status")}
          value={conversation.status}
          onChange={(e) => patch.mutate({ status: e.target.value as Conversation["status"] })}
          className="hidden h-8 w-[112px] text-[13px] sm:block"
        >
          <option value="open">Open</option>
          <option value="pending">Pending</option>
          <option value="solved">Solved</option>
        </Select>
        {canPhoneCall && (
          <Button variant="ghost" size="icon-sm" aria-label="Call from your phone" title={t("Call from your phone")} onClick={() => setPhoneCalling(true)}>
            <PhoneOutgoing />
          </Button>
        )}
        <Button
          variant={conversation.is_bot_active ? "secondary" : "ghost"}
          size="icon-sm"
          aria-label={conversation.is_bot_active ? "Pause chatbot" : "Hand over to chatbot"}
          title={t(conversation.is_bot_active ? "Chatbot is replying. Click to pause it." : "Hand over to chatbot")}
          onClick={() => patch.mutate({ is_bot_active: !conversation.is_bot_active })}
          className={cn(conversation.is_bot_active && "text-accent")}
        >
          <Bot />
        </Button>
        <Button
          variant="ghost"
          size="icon-sm"
          aria-label="Mark solved"
          className="hidden sm:inline-flex"
          onClick={() => patch.mutate({ status: "solved" }, { onSuccess: () => toast.success(t("Marked as solved")) })}
        >
          <CheckCircle2 />
        </Button>
        <Menu
          trigger={(p) => (
            <Button variant="ghost" size="icon-sm" aria-label="More actions" {...p}>
              <MoreVertical />
            </Button>
          )}
          items={[
            // Status controls are hidden in the header on phones; offer them here.
            ...(conversation.status !== "solved"
              ? [{ label: "Mark solved", icon: <CheckCircle2 />, onSelect: () => patch.mutate({ status: "solved" as const }, { onSuccess: () => toast.success(t("Marked as solved")) }) }]
              : [{ label: "Reopen conversation", icon: <CheckCircle2 />, onSelect: () => patch.mutate({ status: "open" as const }) }]),
            {
              label: conversation.is_favorite ? "Remove from favourites" : "Add to favourites",
              icon: <Star />,
              onSelect: () => patch.mutate({ is_favorite: !conversation.is_favorite }),
            },
            {
              label: conversation.is_pinned ? "Unpin conversation" : "Pin conversation",
              icon: conversation.is_pinned ? <PinOff /> : <Pin />,
              onSelect: () => action.mutate(() => (conversation.is_pinned ? conversationsApi.unpin(id) : conversationsApi.pin(id))),
            },
            { label: "Mark as unread", icon: <Mail />, onSelect: () => action.mutate(() => conversationsApi.unread(id)) },
            ...(other
              ? []
              : [
                  {
                    label: "Call on WhatsApp",
                    icon: <Phone />,
                    onSelect: () =>
                      void calls.startCall({
                        contactId: conversation.contact_id,
                        conversationId: id,
                        contactName: contactName(conversation),
                        contactPhone: contactPhone(conversation),
                      }),
                  },
                ]),
            {
              label: "Download transcript",
              icon: <Download />,
              onSelect: async () => {
                try {
                  downloadBlob(await conversationsApi.transcript(id), `transcript-${contactName(conversation)}.txt`)
                } catch (e) {
                  toast.error(errorMessage(e))
                }
              },
            },
            {
              label: conversation.status === "blocked" ? "Unblock contact" : "Block contact",
              icon: <Ban />,
              danger: conversation.status !== "blocked",
              onSelect: () => action.mutate(() => (conversation.status === "blocked" ? conversationsApi.unblock(id) : conversationsApi.block(id))),
            },
            ...(canDelete
              ? [
                  {
                    label: "Delete chat",
                    icon: <Trash2 />,
                    danger: true,
                    onSelect: async () => {
                      const ok = await confirm({
                        title: t("Delete the chat with {name}?", { name: contactName(conversation) }),
                        description: "Its messages, notes and tags leave the inbox for your whole team. The contact and call history stay. If they write again, an empty chat opens.",
                        danger: true,
                        confirmLabel: "Delete chat",
                      })
                      if (ok) remove.mutate(undefined)
                    },
                  },
                ]
              : []),
          ]}
        />
        <Button variant="ghost" size="icon-sm" aria-label="Toggle contact details" onClick={onTogglePanel}>
          <PanelRight />
        </Button>
      </header>
      {phoneCalling && <ClickToCallDialog onClose={() => setPhoneCalling(false)} conversationId={id} name={contactName(conversation)} />}

      <div
        ref={scroller}
        onScroll={(e) => {
          const el = e.currentTarget
          stickToBottom.current = el.scrollHeight - el.scrollTop - el.clientHeight < 80
          if (el.scrollTop < 60 && q.hasNextPage && !q.isFetchingNextPage) void q.fetchNextPage()
        }}
        className="chat-wall scrollbar-thin min-h-0 flex-1 overflow-y-auto px-3 py-4 sm:px-6"
      >
        {q.isLoading ? (
          <SkeletonRows rows={6} />
        ) : q.error ? (
          <ErrorState error={q.error} onRetry={() => q.refetch()} />
        ) : (
          <div className="mx-auto max-w-3xl space-y-2">
            {q.isFetchingNextPage && <p className="text-center text-xs text-muted">{t("Loading earlier messages…")}</p>}
            {messages.length === 0 && (
              <p className="mt-20 text-center text-sm text-muted">{t(other ? "No messages yet." : "No messages yet. Say hello, or send a template to start the conversation.")}</p>
            )}
            {messages.map((m, i) => {
              const day = dayLabel(m.created_at)
              const showDay = i === 0 || dayLabel(messages[i - 1].created_at) !== day
              return (
                <Fragment key={m.id}>
                  {showDay && (
                    <div className="sticky top-0 z-10 flex justify-center py-1">
                      <span className="glass rounded-full px-3 py-0.5 text-[11px] font-medium text-muted shadow-soft">{day}</span>
                    </div>
                  )}
                  <MessageBubble m={m} onRetry={retry} onReply={setReplyTo} onPin={m.id.startsWith("tmp-") ? undefined : (x) => pin.mutate(x)}
                    onReact={other || m.id.startsWith("tmp-") || m.status === "failed" ? undefined : (x, emoji) => react.mutate({ m: x, emoji })}
                  />
                </Fragment>
              )
            })}
            <AnimatePresence>
              {typing && (
                <motion.div initial={{ opacity: 0, y: 6 }} animate={{ opacity: 1, y: 0 }} exit={{ opacity: 0 }} className="flex items-center justify-end gap-2" aria-live="polite">
                  <span className="text-[11px] text-muted">{t("{name} is typing", { name: typingName ?? "" })}</span>
                  <span className="flex gap-1 rounded-2xl rounded-br-md bg-bubble-out px-3 py-3 shadow-soft">
                    {[0, 1, 2].map((d) => (
                      <motion.span key={d} className="size-1.5 rounded-full bg-muted" animate={{ y: [0, -3, 0] }} transition={{ duration: 0.8, repeat: Infinity, delay: d * 0.15 }} />
                    ))}
                  </span>
                </motion.div>
              )}
            </AnimatePresence>
          </div>
        )}
      </div>

      <Composer
        conversationId={id}
        contactName={conversation.contact?.name ?? ""}
        variables={{
          phone: conversation.contact?.phone ?? (conversation.contact?.contact_no ? `+${conversation.contact.country_code ?? ""}${conversation.contact.contact_no}` : ""),
          email: conversation.contact?.email,
          business_name: business?.name,
        }}
        replyTo={replyTo}
        onCancelReply={() => setReplyTo(null)}
        onSendText={sendText}
        onSendFile={sendFile}
        onSendMedia={sendMedia}
        onOpenTemplates={() => setTemplatesOpen(true)}
        onShare={setSharing}
        insert={insert}
        windowClosed={windowClosed}
        channel={channel}
        disabled={conversation.status === "blocked"}
      />
      {sharing === "product" && <SendProductDialog conversationId={id} onClose={() => setSharing(null)} onSent={onShared} onInsert={onInsert} />}
      {sharing === "catalog" && <SendCatalogDialog conversationId={id} onClose={() => setSharing(null)} onSent={onShared} />}
      {sharing === "discount" && <SendDiscountDialog conversationId={id} onClose={() => setSharing(null)} onSent={onShared} onInsert={onInsert} />}
      {sharing === "form" && <SendFormDialog conversationId={id} onClose={() => setSharing(null)} onSent={onShared} />}
      <TemplatePicker
        open={templatesOpen}
        onClose={() => setTemplatesOpen(false)}
        onSend={(t, vars) => {
          const m = { ...base("template", null), template: { name: t.name, language: t.language, body: t.components.find((c) => c.type === "BODY")?.text } }
          stickToBottom.current = true
          void sendBody({ type: "template", template: { name: t.name, language: t.language, variables: vars }, client_message_id: m.client_message_id! }, m)
          setTemplatesOpen(false)
        }}
      />
    </div>
  )
}
