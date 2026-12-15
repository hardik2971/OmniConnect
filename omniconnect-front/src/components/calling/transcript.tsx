"use client"

import { useT } from "@/lib/i18n"
import { cn } from "@/lib/utils"

export interface TranscriptLine {
  /** Our side: the agent or the bot. */
  ours: boolean
  who: string
  text: string
  time?: string
}

/** A written-out call as a chat. */
export function Transcript({ lines }: { lines: TranscriptLine[] }) {
  const t = useT()
  if (!lines.length) return <p className="text-sm text-muted">{t("Nothing was said.")}</p>
  return (
    <ol className="scrollbar-thin max-h-96 space-y-2.5 overflow-y-auto rounded-xl bg-surface-2/60 p-3" tabIndex={0} aria-label={t("What was said")}>
      {lines.map((l, i) => (
        <li key={i} className={cn("max-w-[85%] rounded-xl px-3 py-2 text-sm", l.ours ? "ml-auto bg-primary-soft" : "bg-surface")}>
          <p className="mb-0.5 text-xs text-muted">
            {t(l.who)}
            {l.time && <span className="tabular-nums"> {l.time}</span>}
          </p>
          <p className="whitespace-pre-wrap break-words">{l.text}</p>
        </li>
      ))}
    </ol>
  )
}
