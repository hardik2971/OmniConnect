"use client"

import { motion } from "framer-motion"
import { Badge, StatusBadge } from "@/components/ui/badge"
import { T, translate, useT } from "@/lib/i18n"
import { cn, formatNumber, formatPercent, humanize } from "@/lib/utils"
import type { Campaign } from "@/types/models"

/** Status badge with the campaign wording: `sent` reads "Completed", `sending` is shown as in progress. */
export function CampaignStatusBadge({ status }: { status: string }) {
  if (status === "sent") return <StatusBadge status="completed" />
  if (status === "sending")
    return (
      <Badge tone="primary" dot>
        <T>Sending</T>
      </Badge>
    )
  return <StatusBadge status={status} />
}

/** Human audience description for a campaign row. */
export function audienceLabel(c: Campaign): string {
  switch (c.audience_type) {
    case "segment":
      return c.segment?.name ? translate("Segment: {name}", { name: c.segment.name }) : translate("Segment")
    case "tags":
      return !c.tag_ids?.length ? translate("Tagged contacts") : c.tag_ids.length === 1 ? translate("Tagged contacts (1 tag)") : translate("Tagged contacts ({count} tags)", { count: c.tag_ids.length })
    case "contact_list":
      return translate("Hand-picked contacts")
    case "all_contacts":
      return translate("Everyone")
    default:
      return c.audience_type ? humanize(c.audience_type) : "—"
  }
}

/** Delivery funnel: each stage as a bar relative to recipients. */
export function CampaignFunnel({ c, className }: { c: Campaign; className?: string }) {
  const total = c.total_recipients || c.sent_count || 0
  const stages = [
    { label: "Sent", value: c.sent_count ?? 0, color: "bg-primary/60" },
    { label: "Delivered", value: c.delivered_count ?? 0, color: "bg-primary" },
    { label: "Read", value: c.read_count ?? 0, color: "bg-info" },
    { label: "Replied", value: c.replied_count ?? 0, color: "bg-accent" },
    { label: "Clicked", value: c.website_clicks ?? 0, color: "bg-warning" },
    { label: "Failed", value: c.failed_count ?? 0, color: "bg-danger" },
  ]
  return <FunnelBars stages={stages} total={total} className={className} />
}

/** Labelled bars, each relative to `total`. */
export function FunnelBars({ stages, total, className }: { stages: { label: string; value: number; color: string }[]; total: number; className?: string }) {
  const t = useT()
  return (
    <div className={cn("space-y-3", className)}>
      {stages.map((s, i) => {
        const pct = total ? (s.value / total) * 100 : 0
        return (
          <div key={s.label} className="grid grid-cols-[84px_1fr_110px] items-center gap-3 text-sm">
            <span className="text-muted">{t(s.label)}</span>
            <div className="h-7 overflow-hidden rounded-lg bg-surface-2">
              <motion.div
                className={cn("h-full rounded-lg", s.color)}
                initial={{ width: 0 }}
                animate={{ width: `${Math.max(pct, s.value ? 1.5 : 0)}%` }}
                transition={{ duration: 0.9, delay: i * 0.1, ease: [0.2, 0.7, 0.2, 1] }}
              />
            </div>
            <span className="text-right tabular-nums">
              <span className="font-display font-semibold">{formatNumber(s.value)}</span>{" "}
              <span className="text-xs text-muted">{formatPercent(pct, 0)}</span>
            </span>
          </div>
        )
      })}
    </div>
  )
}

export function MiniProgress({ c }: { c: Campaign }) {
  const total = c.total_recipients || 0
  const seg = (v?: number) => (total ? ((v ?? 0) / total) * 100 : 0)
  return (
    <div className="w-36">
      <div className="flex h-1.5 overflow-hidden rounded-full bg-surface-2">
        <span className="bg-info" style={{ width: `${seg(c.read_count)}%` }} />
        <span className="bg-primary" style={{ width: `${seg((c.delivered_count ?? 0) - (c.read_count ?? 0))}%` }} />
        <span className="bg-danger" style={{ width: `${seg(c.failed_count)}%` }} />
      </div>
      <p className="mt-1 text-[11px] text-muted tabular-nums">
        {formatNumber(c.sent_count)} / {formatNumber(total)} sent
      </p>
    </div>
  )
}
