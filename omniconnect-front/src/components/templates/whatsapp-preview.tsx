"use client"

import { Fragment } from "react"
import { motion } from "framer-motion"
import { CheckCheck, ExternalLink, FileText, ImageIcon, MapPin, Phone, Reply, Copy, Video } from "lucide-react"
import { BrandMark } from "@/components/layout/brand"
import { T, useT } from "@/lib/i18n"
import type { TemplateButton, TemplateComponent } from "@/types/models"

const VAR_RE = /\{\{\s*([\w.]+)\s*\}\}/g

/** Unique variable keys in header + body, in order of appearance. */
export function templateVariables(components: TemplateComponent[]): string[] {
  const keys: string[] = []
  for (const c of components) {
    if ((c.type === "HEADER" && c.format === "TEXT") || c.type === "BODY") {
      for (const m of (c.text ?? "").matchAll(VAR_RE)) if (!keys.includes(m[1])) keys.push(m[1])
    }
  }
  return keys
}

export function fillVariables(text: string, vars: Record<string, string>) {
  return text.replace(VAR_RE, (_, k: string) => vars[k] || `{{${k}}}`)
}

/** Render WhatsApp inline formatting: *bold*, _italic_, ~strike~, ```mono```. */
export function WaText({ text }: { text: string }) {
  const parts = text.split(/(\*[^*\n]+\*|_[^_\n]+_|~[^~\n]+~|```[^`]+```)/g)
  return (
    <>
      {parts.map((p, i) => {
        if (/^\*[^*]+\*$/.test(p)) return <strong key={i}>{p.slice(1, -1)}</strong>
        if (/^_[^_]+_$/.test(p)) return <em key={i}>{p.slice(1, -1)}</em>
        if (/^~[^~]+~$/.test(p)) return <s key={i}>{p.slice(1, -1)}</s>
        if (/^```[^`]+```$/.test(p)) return <code key={i} className="font-mono text-[12px]">{p.slice(3, -3)}</code>
        return <Fragment key={i}>{p}</Fragment>
      })}
    </>
  )
}

const mediaIcon = { IMAGE: ImageIcon, VIDEO: Video, DOCUMENT: FileText, LOCATION: MapPin } as const

function Media({ header, url }: { header?: TemplateComponent; url?: string | null }) {
  if (!header?.format || header.format === "TEXT") return null
  const Icon = mediaIcon[header.format]
  const src = url || header.media_url
  return (
    <div className="flex aspect-[1.9] items-center justify-center bg-surface-2 text-muted">
      {src && header.format === "IMAGE" ? (
        // eslint-disable-next-line @next/next/no-img-element
        <img src={src} alt="" className="size-full object-cover" />
      ) : src && header.format === "VIDEO" ? (
        <video src={src} muted playsInline preload="metadata" className="size-full object-cover" />
      ) : (
        <Icon className="size-8" />
      )}
    </div>
  )
}

function Buttons({ buttons }: { buttons: TemplateButton[] }) {
  const t = useT()
  if (!buttons.length) return null
  return (
    <div className="divide-y divide-border border-t border-border">
      {buttons.map((b, i) => {
        const Icon = b.type === "URL" ? ExternalLink : b.type === "PHONE_NUMBER" ? Phone : b.type === "COPY_CODE" ? Copy : Reply
        return (
          <p key={i} className="flex items-center justify-center gap-1.5 px-2 py-2 text-[13px] font-medium text-info">
            <Icon className="size-3.5 shrink-0" /> <span className="truncate">{b.text || t(b.type === "COPY_CODE" ? "Copy code" : "Button")}</span>
          </p>
        )
      })}
    </div>
  )
}

export function WhatsAppPreview({
  components,
  variables = {},
  empty = "Start writing to see the preview.",
  businessName,
  mediaUrl,
  cards: cardValues = [],
}: {
  components: TemplateComponent[]
  variables?: Record<string, string>
  empty?: string
  businessName?: string
  mediaUrl?: string | null
  /** Values for each card of a carousel. */
  cards?: { vars: Record<string, string>; media?: string }[]
}) {
  const t = useT()
  const header = components.find((c) => c.type === "HEADER")
  const body = components.find((c) => c.type === "BODY")
  const footer = components.find((c) => c.type === "FOOTER")
  const buttons = components.find((c) => c.type === "BUTTONS")?.buttons ?? []
  const cards = components.find((c) => c.type === "CAROUSEL")?.cards ?? []
  const hasContent = !!(header || body?.text || footer || buttons.length || cards.length)

  return (
    <div className="mx-auto w-full max-w-[300px] overflow-hidden rounded-[28px] border-[6px] border-lagoon bg-lagoon shadow-float">
      <div className="flex items-center gap-2 bg-lagoon px-3 py-2.5 text-white">
        <BrandMark size={26} />
        <div className="min-w-0">
          <p className="truncate text-[13px] font-semibold leading-tight">{businessName ?? t("Your business")}</p>
          <p className="text-[10px] text-lagoon-fg/70"><T>Business account</T></p>
        </div>
      </div>
      <div className="chat-wall min-h-[360px] p-3">
        {!hasContent ? (
          <p className="mt-24 text-center text-xs text-muted">{t(empty)}</p>
        ) : (
          <motion.div layout className="max-w-[92%] overflow-hidden rounded-xl rounded-tl-sm bg-bubble-in text-[13px] text-fg shadow-soft">
            <Media header={header} url={mediaUrl} />
            <div className="space-y-1 px-2.5 pb-1.5 pt-2">
              {header?.format === "TEXT" && header.text && (
                <p className="font-semibold">
                  <WaText text={fillVariables(header.text, variables)} />
                </p>
              )}
              {body?.text && (
                <p className="whitespace-pre-wrap break-words leading-snug">
                  <WaText text={fillVariables(body.text, variables)} />
                </p>
              )}
              {footer?.text && <p className="text-[11px] text-muted">{footer.text}</p>}
              <p className="flex items-center justify-end gap-1 text-[10px] text-muted">
                12:30 <CheckCheck className="size-3 text-info" />
              </p>
            </div>
            <Buttons buttons={buttons} />
          </motion.div>
        )}
        {cards.length > 0 && (
          <div className="scrollbar-thin -mx-3 mt-2 flex snap-x scroll-px-3 gap-2 overflow-x-auto px-3 pb-2" tabIndex={0} role="group" aria-label={t("Cards")}>
            {cards.map((c, i) => {
              const text = c.components.find((x) => x.type === "BODY")?.text
              return (
                <div key={i} className="flex w-[210px] shrink-0 snap-start flex-col overflow-hidden rounded-xl bg-bubble-in text-[13px] text-fg shadow-soft">
                  <Media header={c.components.find((x) => x.type === "HEADER")} url={cardValues[i]?.media} />
                  {text && (
                    <p className="flex-1 whitespace-pre-wrap break-words px-2.5 py-2 leading-snug">
                      <WaText text={fillVariables(text, cardValues[i]?.vars ?? {})} />
                    </p>
                  )}
                  <Buttons buttons={c.components.find((x) => x.type === "BUTTONS")?.buttons ?? []} />
                </div>
              )
            })}
          </div>
        )}
      </div>
    </div>
  )
}
