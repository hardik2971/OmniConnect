"use client"

import type { UseQueryResult } from "@tanstack/react-query"
import { StatusBadge } from "@/components/ui/badge"
import { Skeleton } from "@/components/ui/skeleton"
import { useT } from "@/lib/i18n"
import { formatDate } from "@/lib/utils"
import type { IntegrationStatus } from "@/types/models"

function Tile({ letter, hue }: { letter: string; hue: number }) {
  return (
    <span
      className="flex size-11 shrink-0 items-center justify-center rounded-xl font-display text-lg font-semibold text-white shadow-soft"
      style={{ background: `linear-gradient(135deg, hsl(${hue} 70% 52%), hsl(${(hue + 30) % 360} 70% 42%))` }}
      aria-hidden
    >
      {letter}
    </span>
  )
}

export function IntegrationCard({
  name,
  description,
  letter,
  hue,
  status,
  children,
}: {
  name: string
  description: string
  letter: string
  hue: number
  status: UseQueryResult<IntegrationStatus>
  children: React.ReactNode
}) {
  const t = useT()
  const s = status.data
  return (
    <div className="flex h-full flex-col rounded-[var(--radius-lg)] border border-border bg-surface p-5 shadow-soft transition-shadow hover:shadow-lift">
      <div className="flex items-start gap-3">
        <Tile letter={letter} hue={hue} />
        <div className="min-w-0 flex-1">
          <div className="flex items-center justify-between gap-2">
            <h3 className="font-semibold">{name}</h3>
            {status.isLoading ? (
              <Skeleton className="h-5 w-20 rounded-full" />
            ) : (
              <StatusBadge status={status.error ? "error" : s?.connected ? "connected" : "disconnected"} />
            )}
          </div>
          <p className="mt-1 text-[13px] text-muted">{t(description)}</p>
          {s?.connected && (s.account || s.email || s.shop) && (
            <p className="mt-2 truncate text-xs text-fg">
              {s.account ?? s.email ?? s.shop}
              {s.connected_at ? <span className="text-muted">, {t("since {date}", { date: formatDate(s.connected_at) })}</span> : null}
            </p>
          )}
        </div>
      </div>
      <div className="mt-5 flex flex-1 flex-col justify-end gap-3">{children}</div>
    </div>
  )
}
