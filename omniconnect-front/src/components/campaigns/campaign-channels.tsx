"use client"

import { motion } from "framer-motion"
import { ArrowDown, ArrowUp, Check, Radio, X, type LucideIcon } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Select } from "@/components/ui/input"
import { CHANNELS, type Channel } from "@/lib/channels"
import { translate, useT } from "@/lib/i18n"
import { cn, humanize } from "@/lib/utils"
import type { CampaignChannelOption } from "@/types/models"

/** Label and icon of a channel type; a type this screen doesn't know yet gets a plain one. */
export function channelMeta(type?: string | null): { label: string; icon: LucideIcon } {
  const known = type && type in CHANNELS ? CHANNELS[type as Channel] : null
  return { label: translate(known?.label ?? humanize(type ?? "channel")), icon: known?.icon ?? Radio }
}

const REASONS: Record<string, string> = {
  not_connected: "Not connected",
  switched_off: "Switched off",
  channel_removed: "Channel removed",
  no_number: "No phone number",
  no_address: "No address for this channel",
  not_on_channel: "Never wrote to this channel",
  window_closed: "Didn't write in the last 24 hours",
  address_taken: "Number belongs to another contact",
  email_unsubscribed: "Unsubscribed from email",
  delivery_failed: "Not delivered",
  not_delivered_in_time: "Not delivered in time",
  opted_out: "Opted out of campaigns",
  blocked: "Blocked",
  invalid_phone: "Invalid number",
  unreachable: "No channel could reach them",
}

/** Why a channel passed someone over, in words. */
export const reasonLabel = (reason?: string | null) => (reason ? translate(REASONS[reason] ?? humanize(reason)) : "")

/** Who a channel reaches, in words. */
export function reachText(o: CampaignChannelOption, written: boolean): string {
  if (o.channel === "whatsapp") return translate(written ? "People who wrote to you in the last 24 hours" : "Anyone with a WhatsApp number")
  const who = translate(o.reach === "any_number" ? "Anyone with a phone number" : o.reach === "any_address" ? "Anyone with an address for it" : "Only people who wrote to it")
  return o.window === "always" ? translate("{who}, within 24 hours of their last message", { who }) : who
}

/** The first channel a campaign sends on. */
export function ChannelPicker({
  options,
  value,
  onChange,
  written,
}: {
  options: CampaignChannelOption[]
  value: string
  onChange: (key: string) => void
  written: boolean
}) {
  return (
    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
      {options.map((o) => {
        const { label, icon: Icon } = channelMeta(o.channel)
        const active = o.key === value
        return (
          <motion.button
            key={o.key}
            type="button"
            whileHover={o.can_send ? { y: -2 } : undefined}
            whileTap={o.can_send ? { scale: 0.98 } : undefined}
            disabled={!o.can_send && !active}
            onClick={() => onChange(o.key)}
            aria-pressed={active}
            className={cn(
              "relative flex flex-col gap-1 rounded-xl border p-4 text-left transition-colors disabled:opacity-60",
              active ? "border-primary bg-primary-soft/50" : "border-border bg-surface hover:border-primary/40",
            )}
          >
            <span className={cn("mb-1 flex size-9 items-center justify-center rounded-lg [&_svg]:size-4", active ? "bg-primary text-primary-fg" : "bg-surface-2 text-muted")}>
              <Icon />
            </span>
            <span className="truncate pr-6 font-medium">{o.name}</span>
            <span className="text-xs text-muted">{label}</span>
            <span className="text-[13px] text-muted">{o.can_send ? reachText(o, written) : reasonLabel(o.reason)}</span>
            {active && (
              <motion.span layoutId="channel-check" className="absolute right-3 top-3 flex size-5 items-center justify-center rounded-full bg-primary text-primary-fg">
                <Check className="size-3" />
              </motion.span>
            )}
          </motion.button>
        )
      })}
    </div>
  )
}

/** The channels tried next, in order, when someone can't be reached on the first one. */
export function FallbackList({
  options,
  primary,
  value,
  onChange,
}: {
  options: CampaignChannelOption[]
  primary: string
  value: string[]
  onChange: (keys: string[]) => void
}) {
  const t = useT()
  const byKey = new Map(options.map((o) => [o.key, o]))
  const list = value.filter((k) => k !== primary)
  const addable = options.filter((o) => o.key !== primary && !list.includes(o.key))
  const move = (i: number, by: number) => {
    const next = [...list]
    ;[next[i], next[i + by]] = [next[i + by], next[i]]
    onChange(next)
  }

  return (
    <div className="space-y-2">
      {list.length > 0 && (
        <ol className="space-y-2">
          {list.map((key, i) => {
            const o = byKey.get(key)
            const { label, icon: Icon } = channelMeta(o?.channel)
            return (
              <motion.li layout key={key} className="flex items-center gap-3 rounded-xl border border-border bg-surface px-3 py-2">
                <span className="w-5 text-center font-display text-sm font-semibold tabular-nums text-muted">{i + 2}</span>
                <span className="flex size-8 items-center justify-center rounded-lg bg-surface-2 text-muted [&_svg]:size-4">
                  <Icon />
                </span>
                <span className="min-w-0 flex-1">
                  <span className="block truncate text-sm font-medium">{o?.name ?? t("Removed channel")}</span>
                  <span className="block truncate text-xs text-muted">
                    {label}
                    {o && !o.can_send ? `, ${reasonLabel(o.reason).toLowerCase()}` : ""}
                  </span>
                </span>
                <Button variant="ghost" size="icon-sm" aria-label="Try earlier" disabled={i === 0} onClick={() => move(i, -1)}>
                  <ArrowUp />
                </Button>
                <Button variant="ghost" size="icon-sm" aria-label="Try later" disabled={i === list.length - 1} onClick={() => move(i, 1)}>
                  <ArrowDown />
                </Button>
                <Button variant="ghost" size="icon-sm" aria-label="Remove" onClick={() => onChange(list.filter((k) => k !== key))}>
                  <X />
                </Button>
              </motion.li>
            )
          })}
        </ol>
      )}
      {addable.length > 0 && list.length < 5 && (
        <Select aria-label={t("Add a channel to try next")} value="" onChange={(e) => e.target.value && onChange([...list, e.target.value])}>
          <option value="">{list.length ? "Add another channel to try next" : "Add a channel to try next"}</option>
          {addable.map((o) => (
            <option key={o.key} value={o.key}>
              {o.name} ({channelMeta(o.channel).label})
            </option>
          ))}
        </Select>
      )}
    </div>
  )
}
