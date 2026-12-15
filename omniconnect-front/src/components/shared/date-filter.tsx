"use client"

import { Input } from "@/components/ui/input"

/** Two date inputs for a list's toolbar. Empty strings mean no limit. */
export function DateFilter({ from, to, onChange }: { from: string; to: string; onChange: (from: string, to: string) => void }) {
  return (
    <span className="flex items-center gap-1.5 text-[13px] text-muted">
      <Input type="date" aria-label="From date" value={from} max={to || undefined} onChange={(e) => onChange(e.target.value, to)} className="h-9 w-[138px]" />
      to
      <Input type="date" aria-label="To date" value={to} min={from || undefined} onChange={(e) => onChange(from, e.target.value)} className="h-9 w-[138px]" />
    </span>
  )
}
