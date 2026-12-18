"use client"

import { useState, type CSSProperties } from "react"
import { keepPreviousData, useQuery } from "@tanstack/react-query"
import { Search, X } from "lucide-react"
import { contactsApi } from "@/api/contacts.api"
import { Avatar } from "@/components/ui/avatar"
import { Input } from "@/components/ui/input"
import { useDebounce } from "@/hooks/use-debounce"
import { contactPhone } from "@/lib/phone"
import { cn, humanize } from "@/lib/utils"
import { TINTS, type Tint } from "@/types/crm"
import { useT } from "@/lib/i18n"

/** CSS colour for a stored colour name. */
export const tint = (color?: Tint | null) => `var(--tint-${color ?? "slate"})`

/** Soft background with readable text in the same hue, for chips and calendar entries. */
export function tintSoft(color?: Tint | null): CSSProperties {
  return {
    background: `color-mix(in oklab, ${tint(color)} 14%, var(--surface))`,
    color: `color-mix(in oklab, ${tint(color)} 72%, var(--fg))`,
  }
}

export function TintDot({ color, className }: { color?: Tint | null; className?: string }) {
  return <span aria-hidden className={cn("inline-block size-2.5 shrink-0 rounded-full", className)} style={{ background: tint(color) }} />
}

export function TintPicker({ value, onChange, label = "Colour" }: { value: Tint; onChange: (t: Tint) => void; label?: string }) {
  const tr = useT()
  return (
    <div role="radiogroup" aria-label={tr(label)} className="flex flex-wrap gap-1.5">
      {TINTS.map((t) => (
        <button
          key={t}
          type="button"
          role="radio"
          aria-checked={value === t}
          aria-label={tr(humanize(t))}
          onClick={() => onChange(t)}
          className={cn("flex size-7 items-center justify-center rounded-full border-2 transition-colors", value === t ? "border-fg" : "border-transparent hover:border-border")}
        >
          <TintDot color={t} className="size-4" />
        </button>
      ))}
    </div>
  )
}

/** Search-as-you-type contact field. */
export function ContactPicker({
  value,
  onChange,
  id,
}: {
  value: { id: string; name: string } | null
  onChange: (c: { id: string; name: string } | null) => void
  id?: string
}) {
  const [q, setQ] = useState("")
  const [open, setOpen] = useState(false)
  const t = useT()
  const search = useDebounce(q.trim(), 250)
  const list = useQuery({
    queryKey: ["contacts", "picker", search],
    queryFn: () => contactsApi.list({ search: search || undefined, per_page: 8 }),
    enabled: open && !value,
    placeholderData: keepPreviousData,
  })
  if (value)
    return (
      <div className="flex h-10 items-center gap-2 rounded-[10px] border border-border bg-surface px-2">
        <Avatar name={value.name} size={24} />
        <span className="min-w-0 flex-1 truncate text-sm">{value.name}</span>
        <button type="button" aria-label={t("Choose another contact")} onClick={() => onChange(null)} className="rounded-md p-1 text-muted hover:bg-surface-2 hover:text-fg">
          <X className="size-4" />
        </button>
      </div>
    )
  return (
    <div onBlur={(e) => !e.currentTarget.contains(e.relatedTarget) && setOpen(false)}>
      <Input
        id={id}
        icon={<Search />}
        value={q}
        autoComplete="off"
        placeholder="Search name or number"
        onFocus={() => setOpen(true)}
        onChange={(e) => {
          setQ(e.target.value)
          setOpen(true)
        }}
      />
      {open && (
        <ul className="scrollbar-thin mt-1 max-h-48 overflow-y-auto rounded-xl border border-border bg-surface p-1 shadow-soft">
          {list.data?.items.map((c) => (
            <li key={c.id}>
              <button
                type="button"
                className="flex w-full items-center gap-2.5 rounded-lg px-2 py-1.5 text-left hover:bg-surface-2 focus-visible:bg-surface-2"
                onClick={() => {
                  onChange({ id: c.id, name: c.name })
                  setOpen(false)
                  setQ("")
                }}
              >
                <Avatar name={c.name} size={26} />
                <span className="min-w-0">
                  <span className="block truncate text-sm">{c.name}</span>
                  <span className="block text-xs text-muted">{contactPhone(c)}</span>
                </span>
              </button>
            </li>
          ))}
          {list.data?.items.length === 0 && <li className="px-2 py-3 text-center text-sm text-muted">{t("No contacts match.")}</li>}
          {list.isLoading && <li className="px-2 py-3 text-center text-sm text-muted">{t("Searching…")}</li>}
        </ul>
      )}
    </div>
  )
}
