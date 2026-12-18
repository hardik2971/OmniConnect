"use client"

import { useQuery } from "@tanstack/react-query"
import { Clock, PhoneIncoming, PhoneOutgoing } from "lucide-react"
import { phoneCallsApi } from "@/api/phone.api"
import { StatCard } from "@/components/shared/stat-card"
import { T, useT } from "@/lib/i18n"
import { cn, formatNumber } from "@/lib/utils"

/** Call minutes this month, in all, by direction and per number. */
export function CallMinutes({ className }: { className?: string }) {
  const t = useT()
  const q = useQuery({ queryKey: ["phone", "usage"], queryFn: phoneCallsApi.usage, refetchInterval: 60_000 })
  const u = q.data
  if (q.error) return null
  const lines = (u?.lines ?? []).filter((l) => l.minutes > 0)
  return (
    <div className={cn("space-y-3", className)}>
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <StatCard
          label="Call minutes this month"
          value={u?.minutes}
          loading={q.isLoading}
          icon={<Clock />}
          hint={
            u && u.limit !== null
              ? t("{remaining} minutes left of {limit} in your plan", { remaining: formatNumber(u.remaining ?? Math.max(0, u.limit - u.minutes)), limit: formatNumber(u.limit) })
              : t("{count} calls", { count: formatNumber(u?.calls ?? 0) })
          }
        />
        <StatCard label="Incoming minutes" value={u?.inbound_minutes} loading={q.isLoading} icon={<PhoneIncoming />} tone="info" />
        <StatCard label="Outgoing minutes" value={u?.outbound_minutes} loading={q.isLoading} icon={<PhoneOutgoing />} tone="accent" />
      </div>
      {lines.length > 1 && (
        <ul className="flex flex-wrap gap-x-5 gap-y-1 text-xs text-muted">
          {lines.map((l) => (
            <li key={l.id ?? "none"}>
              <span className="font-medium text-fg">{l.name ?? l.number ?? t("Removed number")}</span>{" "}
              <span className="tabular-nums">{t("{minutes} min", { minutes: formatNumber(l.minutes) })}</span>
            </li>
          ))}
        </ul>
      )}
      <p className="text-xs text-muted">
        <T>Each call counts in whole minutes, rounded up. Your phone provider, Twilio or Exotel, bills you for the calls.</T>
      </p>
    </div>
  )
}
