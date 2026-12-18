"use client"

import { useState } from "react"
import { AnimatePresence, motion } from "framer-motion"
import { X } from "lucide-react"
import { cn } from "@/lib/utils"
import { useT } from "@/lib/i18n"

/** Free-text chips (tags, emails, keywords). Enter or comma adds; Backspace removes. */
export function ChipInput({
  value,
  onChange,
  placeholder = "Type and press Enter",
  suggestions,
  className,
}: {
  value: string[]
  onChange: (v: string[]) => void
  placeholder?: string
  suggestions?: string[]
  className?: string
}) {
  const t = useT()
  const [draft, setDraft] = useState("")
  const add = (raw: string) => {
    const v = raw.trim().replace(/,$/, "")
    if (v && !value.includes(v)) onChange([...value, v])
    setDraft("")
  }
  const open = suggestions?.filter((s) => !value.includes(s) && s.toLowerCase().includes(draft.toLowerCase())).slice(0, 6) ?? []
  return (
    <div className={cn("relative", className)}>
      <div className="flex min-h-10 flex-wrap items-center gap-1.5 rounded-[10px] border border-border bg-surface px-2 py-1.5 focus-within:border-primary focus-within:shadow-[0_0_0_3px_color-mix(in_oklab,var(--primary)_18%,transparent)]">
        <AnimatePresence initial={false}>
          {value.map((v) => (
            <motion.span
              key={v}
              layout
              initial={{ scale: 0.8, opacity: 0 }}
              animate={{ scale: 1, opacity: 1 }}
              exit={{ scale: 0.8, opacity: 0 }}
              className="inline-flex items-center gap-1 rounded-md bg-primary-soft px-2 py-0.5 text-xs font-medium text-primary-strong"
            >
              {v}
              <button type="button" aria-label={t("Remove {name}", { name: v })} onClick={() => onChange(value.filter((x) => x !== v))}>
                <X className="size-3" />
              </button>
            </motion.span>
          ))}
        </AnimatePresence>
        <input
          value={draft}
          onChange={(e) => (e.target.value.endsWith(",") ? add(e.target.value) : setDraft(e.target.value))}
          onKeyDown={(e) => {
            if (e.key === "Enter") {
              e.preventDefault()
              add(draft)
            } else if (e.key === "Backspace" && !draft && value.length) onChange(value.slice(0, -1))
          }}
          onBlur={() => draft && add(draft)}
          placeholder={value.length ? "" : t(placeholder)}
          className="min-w-[120px] flex-1 bg-transparent text-sm outline-none placeholder:text-muted/70"
        />
      </div>
      {draft && open.length > 0 && (
        <div className="absolute z-20 mt-1 w-full rounded-lg border border-border bg-surface p-1 shadow-lift">
          {open.map((s) => (
            <button
              key={s}
              type="button"
              onMouseDown={(e) => {
                e.preventDefault()
                add(s)
              }}
              className="block w-full rounded-md px-2 py-1.5 text-left text-sm hover:bg-surface-2"
            >
              {s}
            </button>
          ))}
        </div>
      )}
    </div>
  )
}
