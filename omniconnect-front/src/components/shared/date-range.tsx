"use client"

import { Tabs } from "@/components/ui/tabs"

export type RangeKey = "7d" | "30d" | "90d"

export function rangeToParams(r: RangeKey): { from: string; to: string } {
  const days = r === "7d" ? 7 : r === "30d" ? 30 : 90
  const to = new Date()
  const from = new Date(to.getTime() - days * 86400_000)
  return { from: from.toISOString().slice(0, 10), to: to.toISOString().slice(0, 10) }
}

export function DateRange({ value, onChange }: { value: RangeKey; onChange: (v: RangeKey) => void }) {
  return (
    <Tabs<RangeKey>
      size="sm"
      value={value}
      onChange={onChange}
      items={[
        { value: "7d", label: "7 days" },
        { value: "30d", label: "30 days" },
        { value: "90d", label: "90 days" },
      ]}
    />
  )
}
