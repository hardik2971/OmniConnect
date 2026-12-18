/* eslint-disable @next/next/no-img-element */
"use client"

import { motion } from "framer-motion"
import { AlertCircle, Bot, Check, CheckCheck, ClipboardList, Clock, FileText, MapPin, Megaphone, Package, Pin, RotateCw, SmilePlus } from "lucide-react"
import { WaText } from "@/components/templates/whatsapp-preview"
import { EmailHeader } from "@/components/inbox/email-message"
import { activityText } from "@/lib/activity"
import { answerText } from "@/lib/flow-answers"
import { cn, formatTime, humanize } from "@/lib/utils"
import type { Message, MessageReaction } from "@/types/models"
import { T, useT } from "@/lib/i18n"

const QUICK_REACTIONS = ["👍", "❤️", "😂", "😮", "😢", "🙏"]

/** Normalises the API's reaction list (or a legacy `{who: emoji}` map) to entries. */
function reactionList(r: Message["reactions"]): MessageReaction[] {
  if (!r) return []
  if (Array.isArray(r)) return r.filter((x) => x && typeof x.emoji === "string" && x.emoji !== "")
  return Object.entries(r)
    .filter(([, v]) => typeof v === "string" && v !== "")
    .map(([by, emoji]) => ({ by, emoji }))
}

export function StatusTicks({ status }: { status: Message["status"] }) {
  const t = useT()
  if (status === "queued") return <Clock className="size-3.5 text-muted" aria-label={t("Queued")} />
  if (status === "sent") return <Check className="size-3.5 text-muted" aria-label={t("Sent")} />
  if (status === "delivered") return <CheckCheck className="size-3.5 text-muted" aria-label={t("Delivered")} />
  if (status === "read") return <CheckCheck className="size-3.5 text-info" aria-label={t("Read")} />
  if (status === "failed") return <AlertCircle className="size-3.5 text-danger" aria-label={t("Failed")} />
  return null
}

function Media({ m }: { m: Message }) {
  const media = m.media
  const t = useT()
  if (!media?.url) return null
  if (m.type === "image" || m.type === "sticker")
    return <img src={media.url} alt={media.caption ?? t("Image")} className={cn("rounded-lg object-cover", m.type === "sticker" ? "size-32" : "max-h-72 w-full")} />
  if (m.type === "video") return <video src={media.url} controls className="max-h-72 w-full rounded-lg" />
  if (m.type === "audio") return <audio src={media.url} controls className="w-60" />
  return (
    <a href={media.url} target="_blank" rel="noreferrer" className="flex items-center gap-2.5 rounded-lg bg-black/5 p-2.5 dark:bg-white/5">
      <FileText className="size-8 text-primary" />
      <span className="min-w-0">
        <span className="block truncate text-sm font-medium">{media.file_name ?? t("Document")}</span>
        <span className="text-xs text-muted">{media.mime_type}</span>
      </span>
    </a>
  )
}

export function MessageBubble({
  m,
  onRetry,
  onReply,
  onPin,
  onReact,
}: {
  m: Message
  onRetry?: (m: Message) => void
  onReply?: (m: Message) => void
  onPin?: (m: Message) => void
  /** Sends (or with "" removes) the business's reaction on WhatsApp. */
  onReact?: (m: Message, emoji: string) => void
}) {
  const t = useT()
  if (m.type === "system")
    return (
      <div className="my-2 flex justify-center">
        <span className="rounded-full bg-surface/80 px-3 py-1 text-xs text-muted shadow-soft">{activityText(m.text)}</span>
      </div>
    )
  const out = m.direction === "out"
  const bot = m.sender?.type === "bot"
  const reactions = reactionList(m.reactions)
  const mine = reactions.find((r) => r.by === "business")?.emoji
  return (
    <motion.div
      initial={{ opacity: 0, y: 8, scale: 0.98 }}
      animate={{ opacity: 1, y: 0, scale: 1 }}
      transition={{ type: "spring", stiffness: 420, damping: 32 }}
      className={cn("group flex", out ? "justify-end" : "justify-start")}
    >
      <div
        className={cn(
          "relative max-w-[min(78%,560px)] rounded-2xl px-3 py-2 text-[14px] shadow-soft",
          out ? "rounded-br-md bg-bubble-out" : "rounded-bl-md bg-bubble-in",
          m.status === "failed" && "ring-1 ring-danger/50",
        )}
      >
        {out && m.sender && (
          <p className={cn("mb-0.5 flex items-center gap-1 text-[11px] font-medium", bot ? "text-accent" : "text-primary-strong")}>
            {bot && <Bot className="size-3" />} {m.sender.name}
          </p>
        )}
        {m.reply_to && (
          <div className="mb-1.5 rounded-md border-l-2 border-primary bg-black/5 px-2 py-1 text-xs text-muted dark:bg-white/5">
            {m.reply_to.text ?? t("Media")}
          </div>
        )}
        {m.email && <EmailHeader m={m} />}
        {m.pin && (
          <p className="mb-1 flex items-center gap-1 text-[11px] text-muted">
            <Pin className="size-3" /> <T>Pinned</T>
          </p>
        )}
        {m.referral && (
          <div className="mb-1.5 rounded-md border-l-2 border-accent bg-black/5 px-2 py-1 text-xs dark:bg-white/5">
            <p className="flex items-center gap-1 font-medium text-accent">
              <Megaphone className="size-3" /> {t(m.referral.source_type === "post" ? "From a post" : "From an ad")}
            </p>
            {m.referral.headline && <p className="font-medium">{m.referral.headline}</p>}
            {m.referral.body && <p className="line-clamp-2 text-muted">{m.referral.body}</p>}
          </div>
        )}
        {m.interactive?.flow_response && (
          <div className="mb-1 min-w-48">
            <p className="mb-1 flex items-center gap-1 text-[11px] font-medium text-accent">
              <ClipboardList className="size-3" /> <T>Form answers</T>
            </p>
            <dl className="space-y-1">
              {Object.entries(m.interactive.flow_response).map(([k, v]) => (
                <div key={k}>
                  <dt className="text-[11px] text-muted">{humanize(k)}</dt>
                  <dd className="whitespace-pre-wrap break-words">{answerText(v)}</dd>
                </div>
              ))}
            </dl>
          </div>
        )}
        {out && (m.interactive?.variant === "product_list" || m.interactive?.variant === "catalog_message") && (
          <p className="mb-1 flex items-center gap-1 text-[11px] font-medium text-muted">
            <Package className="size-3" /> {t(m.interactive.variant === "catalog_message" ? "WhatsApp catalog" : "Product list")}
          </p>
        )}
        {out && (m.interactive?.variant === "flow" || m.interactive?.variant === "product") && (
          <p className="mb-1 flex items-center gap-1 text-[11px] font-medium text-muted">
            {m.interactive.variant === "flow" ? <ClipboardList className="size-3" /> : <Package className="size-3" />}
            {t(m.interactive.variant === "flow" ? "Form" : "Product card")}
          </p>
        )}
        <Media m={m} />
        {m.type === "template" && (
          <div className="mb-1 text-[11px] font-medium text-muted">{t("Template:")} {m.template?.name}</div>
        )}
        {m.type === "location" && m.location && (
          <a
            className="flex items-center gap-1.5 text-primary underline-offset-2 hover:underline"
            href={`https://maps.google.com/?q=${m.location.latitude},${m.location.longitude}`}
            target="_blank"
            rel="noreferrer"
          >
            <MapPin className="size-4" /> {m.location.name ?? t("Shared location")}
          </a>
        )}
        {!m.interactive?.flow_response && (m.text || m.template?.body || m.media?.caption) && (
          <p className="whitespace-pre-wrap break-words leading-relaxed"><WaText text={m.text ?? m.template?.body ?? m.media?.caption ?? ""} /></p>
        )}
        {m.interactive?.buttons?.length ? (
          <div className="mt-2 grid gap-1">
            {m.interactive.buttons.map((b) => (
              <span key={b} className="rounded-md border border-black/10 py-1 text-center text-xs font-medium text-info dark:border-white/10">
                {b}
              </span>
            ))}
          </div>
        ) : null}
        <div className="mt-1 flex items-center justify-end gap-1 text-[10.5px] text-muted">
          {formatTime(m.created_at)}
          {out && <StatusTicks status={m.status} />}
        </div>
        {reactions.length > 0 && (
          <span
            className="absolute -bottom-3 right-2 rounded-full border border-border bg-surface px-1.5 text-xs shadow-soft"
            title={reactions.map((r) => `${r.emoji} ${t(r.by === "business" ? "you" : "customer")}`).join(", ")}
          >
            {reactions.map((r) => r.emoji).join("")}
          </span>
        )}
        {m.status === "failed" && (
          <button onClick={() => onRetry?.(m)} className="mt-1 flex items-center gap-1 text-xs font-medium text-danger hover:underline">
            <RotateCw className="size-3" /> {m.error?.message ? t("{error}. Retry", { error: m.error.message }) : t("Not sent. Retry")}
          </button>
        )}
        <div
          className={cn(
            "absolute top-1 hidden gap-0.5 rounded-lg border border-border bg-surface p-0.5 shadow-lift group-hover:flex",
            out ? "-left-16" : "-right-16",
          )}
        >
          {onReply && (
            <button onClick={() => onReply(m)} className="rounded px-1.5 py-0.5 text-[11px] text-muted hover:bg-surface-2 hover:text-fg">
              <T>Reply</T>
            </button>
          )}
          {onPin && (
            <button onClick={() => onPin(m)} aria-label={t("Pin message")} className="rounded px-1 py-0.5 text-muted hover:bg-surface-2 hover:text-fg">
              <Pin className="size-3" />
            </button>
          )}
          {onReact && (
            <span className="group/react relative flex">
              <button aria-label={t("React to message")} aria-haspopup="true" className="peer rounded px-1 py-0.5 text-muted hover:bg-surface-2 hover:text-fg">
                <SmilePlus className="size-3" />
              </button>
              <span
                role="menu"
                aria-label={t("Reactions")}
                className={cn(
                  "absolute top-full z-10 mt-1 hidden gap-0.5 rounded-full border border-border bg-surface p-1 shadow-lift group-hover/react:flex peer-focus:flex focus-within:flex",
                  out ? "right-0" : "left-0",
                )}
              >
                {QUICK_REACTIONS.map((e) => (
                  <button
                    key={e}
                    role="menuitem"
                    aria-label={mine === e ? `Remove ${e} reaction` : `React ${e}`}
                    onClick={() => onReact(m, mine === e ? "" : e)}
                    className={cn("rounded-full px-1 text-base leading-6 hover:bg-surface-2", mine === e && "bg-primary-soft")}
                  >
                    {e}
                  </button>
                ))}
              </span>
            </span>
          )}
        </div>
      </div>
    </motion.div>
  )
}
