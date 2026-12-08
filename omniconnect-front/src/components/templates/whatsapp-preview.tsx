"use client"

import { Fragment } from "react"
import { motion } from "framer-motion"
import { CheckCheck, ExternalLink, FileText, ImageIcon, MapPin, Phone, Reply, Copy, Video } from "lucide-react"
import { BrandMark } from "@/components/layout/brand"
import type { TemplateComponent } from "@/types/models"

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

export function WhatsAppPreview({
  components,
  variables = {},
  empty = "Start writing to see the preview.",
  businessName = "Your business",
  mediaUrl,
}: {
  components: TemplateComponent[]
  variables?: Record<string, string>
  empty?: string
  businessName?: string
  mediaUrl?: string | null
}) {
  const header = components.find((c) => c.type === "HEADER")
  const body = components.find((c) => c.type === "BODY")
  const footer = components.find((c) => c.type === "FOOTER")
  const buttons = components.find((c) => c.type === "BUTTONS")?.buttons ?? []
  const hasContent = !!(header || body?.text || footer || buttons.length)
  const MediaIcon = header && header.format && header.format !== "TEXT" ? mediaIcon[header.format] : null

  return (
    <div className="mx-auto w-full max-w-[300px] overflow-hidden rounded-[28px] border-[6px] border-lagoon bg-lagoon shadow-float">
      <div className="flex items-center gap-2 bg-lagoon px-3 py-2.5 text-white">
        <BrandMark size={26} />
        <div className="min-w-0">
          <p className="truncate text-[13px] font-semibold leading-tight">{businessName}</p>
          <p className="text-[10px] text-lagoon-fg/70">Business account</p>
        </div>
      </div>
      <div className="chat-wall min-h-[360px] p-3">
        {!hasContent ? (
          <p className="mt-24 text-center text-xs text-muted">{empty}</p>
        ) : (
          <motion.div layout className="max-w-[92%] overflow-hidden rounded-xl rounded-tl-sm bg-bubble-in text-[13px] text-fg shadow-soft">
            {header && header.format && header.format !== "TEXT" && (
              <div className="flex aspect-[1.9] items-center justify-center bg-surface-2 text-muted">
                {mediaUrl && header.format === "IMAGE" ? (
                  // eslint-disable-next-line @next/next/no-img-element
                  <img src={mediaUrl} alt="" className="size-full object-cover" />
                ) : (
                  MediaIcon && <MediaIcon className="size-8" />
                )}
              </div>
            )}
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
            {buttons.length > 0 && (
              <div className="divide-y divide-border border-t border-border">
                {buttons.map((b, i) => {
                  const Icon = b.type === "URL" ? ExternalLink : b.type === "PHONE_NUMBER" ? Phone : b.type === "COPY_CODE" ? Copy : Reply
                  return (
                    <p key={i} className="flex items-center justify-center gap-1.5 py-2 text-[13px] font-medium text-info">
                      <Icon className="size-3.5" /> {b.text || (b.type === "COPY_CODE" ? "Copy code" : "Button")}
                    </p>
                  )
                })}
              </div>
            )}
          </motion.div>
        )}
      </div>
    </div>
  )
}
