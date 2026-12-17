"use client"

import { Switch } from "@/components/ui/switch"
import { Badge, type Tone } from "@/components/ui/badge"
import { confirm } from "@/components/shared/confirm"
import { adsApi, type AdFigures } from "@/api/ads.api"
import { useMutate } from "@/hooks/use-mutate"
import { useT } from "@/lib/i18n"
import { canAccess } from "@/lib/rbac"
import { formatCurrency, formatNumber, humanize } from "@/lib/utils"
import { useAuthStore } from "@/store/auth-store"

export const DAYS = [
  { value: 7, label: "Last 7 days" },
  { value: 30, label: "Last 30 days" },
  { value: 90, label: "Last 90 days" },
]

/** Spending money is for owners and administrators, the roles that can open the workspace settings. */
export const useCanSpend = () => canAccess(useAuthStore((s) => s.roles), "settings")

const DELIVERY: Record<string, [string, Tone]> = {
  active: ["Running", "success"],
  paused: ["Off", "neutral"],
  campaign_paused: ["Campaign is off", "neutral"],
  adset_paused: ["Ad set is off", "neutral"],
  in_process: ["Being prepared", "info"],
  pending_review: ["In review", "warning"],
  preapproved: ["Approved", "success"],
  disapproved: ["Not approved", "danger"],
  with_issues: ["Has a problem", "danger"],
  pending_billing_info: ["Payment details needed", "danger"],
  archived: ["Archived", "neutral"],
}

/** Our words for Meta's delivery status, untranslated. */
export const deliveryLabel = (status: string) => DELIVERY[status]?.[0] ?? humanize(status)

const OBJECTIVES: Record<string, string> = {
  OUTCOME_ENGAGEMENT: "Engagement",
  OUTCOME_LEADS: "Leads",
  OUTCOME_TRAFFIC: "Traffic",
  OUTCOME_SALES: "Sales",
  OUTCOME_AWARENESS: "Awareness",
  OUTCOME_APP_PROMOTION: "App promotion",
  MESSAGES: "Messages",
}

/** What a campaign is optimised for, in plain words, untranslated. */
export const objectiveLabel = (objective: string | null) => (objective ? (OBJECTIVES[objective] ?? humanize(objective.replace(/^OUTCOME_/, "").toLowerCase())) : null)

export function DeliveryBadge({ status }: { status: string }) {
  const t = useT()
  const [label, tone] = DELIVERY[status] ?? [humanize(status), "neutral"]
  return (
    <Badge tone={tone} dot>
      {t(label)}
    </Badge>
  )
}

/** Switching on starts spending, so it is asked first. */
export function OnOffSwitch({ id, name, isOn, budget }: { id: string; name: string; isOn: boolean; budget?: string | null }) {
  const t = useT()
  const set = useMutate((on: boolean) => adsApi.setOn(id, on), { success: (d) => (d.is_on ? "Switched on" : "Switched off"), invalidate: [["ads"]] })
  return (
    <Switch
      checked={set.isPending ? !!set.variables : isOn}
      disabled={set.isPending}
      label={t("{name}: on or off", { name })}
      onCheckedChange={async (on) => {
        if (on && !(await confirm({
          title: t("Switch on {name}?", { name }),
          description: budget ? t("Meta starts showing it and charges your ad account up to {budget}.", { budget }) : t("Meta starts showing it and charges your ad account."),
          confirmLabel: "Switch on",
        }))) return
        set.mutate(on)
      }}
    />
  )
}

export function budgetText(daily: number | null, lifetime: number | null, currency: string, t: (s: string, v?: Record<string, string>) => string): string | null {
  if (daily) return t("{amount} a day", { amount: formatCurrency(daily, currency) })
  return lifetime ? t("{amount} in total", { amount: formatCurrency(lifetime, currency) }) : null
}

/** The figures of one ad set or ad in one line. */
export function FigureLine({ f, currency }: { f: AdFigures; currency: string }) {
  const t = useT()
  const items: [string, string][] = [
    ["Spent", formatCurrency(f.spend, currency)],
    ["Chats", formatNumber(f.conversations)],
    ["Per chat", f.cost_per_conversation === null ? "—" : formatCurrency(f.cost_per_conversation, currency)],
    ["Clicks", formatNumber(f.link_clicks)],
    ["People reached", formatNumber(f.reach)],
  ]
  return (
    <dl className="flex flex-wrap gap-x-6 gap-y-2 text-sm">
      {items.map(([label, value]) => (
        <div key={label}>
          <dt className="text-xs text-muted">{t(label)}</dt>
          <dd className="font-medium tabular-nums">{value}</dd>
        </div>
      ))}
    </dl>
  )
}
