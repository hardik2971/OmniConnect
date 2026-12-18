"use client"

import { CalendarDays, ChevronDown, Star, X } from "lucide-react"
import { cn } from "@/lib/utils"
import { T, useT } from "@/lib/i18n"
import type { FormField, FormScreen } from "@/components/form-builder/form-types"

const box = "rounded-lg border border-border bg-surface px-2.5 text-[12px] text-muted"

function Question({ field: f }: { field: FormField }) {
  const t = useT()
  const label = f.label || t("Untitled question")
  if (f.type === "large-heading") return <p className="text-[15px] font-semibold leading-snug">{f.label || t("Heading")}</p>
  if (f.type === "small-text") return <p className="text-[11px] text-muted">{f.label || t("Small text")}</p>
  if (f.type === "opt-in")
    return (
      <p className="flex items-start gap-2 text-[12px]">
        <span className="mt-0.5 size-3.5 shrink-0 rounded border border-muted" /> {label}
      </p>
    )
  const options = f.options.filter((o) => o.trim())
  return (
    <div className="space-y-1">
      <p className="text-[12px] font-medium">
        {label}
        {!f.required && <span className="font-normal text-muted"> {t("(optional)")}</span>}
      </p>
      {f.type === "short-answer" && <div className={cn(box, "h-8")} />}
      {f.type === "paragraph" && <div className={cn(box, "h-16")} />}
      {f.type === "date" && (
        <div className={cn(box, "flex h-8 items-center justify-between")}>
          <T>Choose a date</T> <CalendarDays className="size-3.5" />
        </div>
      )}
      {f.type === "dropdown" && (
        <div className={cn(box, "flex h-8 items-center justify-between gap-2")}>
          <span className="truncate">{options[0] ?? t("Choose")}</span> <ChevronDown className="size-3.5 shrink-0" />
        </div>
      )}
      {f.type === "rating" && (
        <div className="flex gap-1 text-warning" aria-label={t("Five stars")}>
          {[1, 2, 3, 4, 5].map((i) => (
            <Star key={i} className="size-5" />
          ))}
        </div>
      )}
      {(f.type === "single-choice" || f.type === "multi-choice") &&
        (options.length ? options : [t("Option")]).map((o, i) => (
          <p key={i} className="flex items-center gap-2 text-[12px]">
            <span className={cn("size-3.5 shrink-0 border border-muted", f.type === "single-choice" ? "rounded-full" : "rounded")} /> <span className="min-w-0 break-words">{o}</span>
          </p>
        ))}
      {f.supporting_text && f.type !== "dropdown" && <p className="text-[11px] text-muted">{f.supporting_text}</p>}
    </div>
  )
}

/** One screen of the form, roughly as WhatsApp shows it. */
export function FormPreview({ screen, name, last }: { screen: FormScreen; name: string; last: boolean }) {
  const t = useT()
  return (
    <div className="mx-auto w-full max-w-[300px] overflow-hidden rounded-[28px] border-[6px] border-lagoon bg-lagoon shadow-float">
      <div className="chat-wall px-3 pt-10">
        <div className="flex max-h-[520px] min-h-[440px] flex-col rounded-t-2xl bg-surface text-fg">
          <div className="flex items-center gap-2 border-b border-border px-3 py-2.5">
            <X className="size-4 text-muted" />
            <p className="min-w-0 flex-1 truncate text-center text-[13px] font-semibold">{screen.title || name || t("Untitled screen")}</p>
            <span className="size-4" />
          </div>
          <div className="scrollbar-thin flex-1 space-y-3.5 overflow-y-auto p-3">
            {screen.subtitle && <p className="text-[13px] font-medium">{screen.subtitle}</p>}
            {screen.fields.length ? (
              screen.fields.map((f) => <Question key={f.key} field={f} />)
            ) : (
              <p className="pt-24 text-center text-xs text-muted">{t("Add a question to see it here.")}</p>
            )}
          </div>
          <div className="border-t border-border p-3">
            <p className="truncate rounded-full bg-primary px-3 py-2 text-center text-[13px] font-medium text-primary-fg">{screen.button_label || t(last ? "Submit" : "Continue")}</p>
          </div>
        </div>
      </div>
    </div>
  )
}
