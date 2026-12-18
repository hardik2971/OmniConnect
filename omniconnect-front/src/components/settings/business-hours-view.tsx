"use client"

import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { motion } from "framer-motion"
import { Copy, Save } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Field, Input, Select, Textarea } from "@/components/ui/input"
import { Switch } from "@/components/ui/switch"
import { Skeleton } from "@/components/ui/skeleton"
import { PageHeader } from "@/components/shared/page-header"
import { ErrorState } from "@/components/shared/states"
import { businessHoursApi } from "@/api/settings.api"
import { useMutate } from "@/hooks/use-mutate"
import { browserTimezone, canonicalTimezone, timezoneOptions } from "@/lib/timezones"
import { cn } from "@/lib/utils"
import { useT } from "@/lib/i18n"
import type { BusinessHours, BusinessHoursDay } from "@/types/models"

const DAYS: BusinessHoursDay["day"][] = ["monday", "tuesday", "wednesday", "thursday", "friday", "saturday", "sunday"]
const dayName = (d: string) => d.charAt(0).toUpperCase() + d.slice(1)

function normalize(data: BusinessHours | null | undefined): BusinessHours {
  // The business timezone wins; the browser zone (canonicalised: Asia/Calcutta → Asia/Kolkata) only fills a gap.
  const tz = canonicalTimezone(data?.timezone) ?? data?.timezone ?? browserTimezone()
  const days = DAYS.map((d) => {
    const found = data?.days?.find((x) => x.day === d)
    return found ?? { day: d, enabled: !["saturday", "sunday"].includes(d), start: "09:00", end: "18:00" }
  })
  return { timezone: tz, enabled: data?.enabled ?? true, days, away_message: data?.away_message ?? "" }
}

function Editor({ initial }: { initial: BusinessHours }) {
  const t = useT()
  const [state, setState] = useState<BusinessHours>(initial)
  const save = useMutate((b: BusinessHours) => businessHoursApi.update(b), { success: "Business hours saved", invalidate: [["business-hours"]] })
  const setDay = (i: number, patch: Partial<BusinessHoursDay>) =>
    setState((s) => ({ ...s, days: s.days.map((d, j) => (j === i ? { ...d, ...patch } : d)) }))
  const copyToWeekdays = (i: number) =>
    setState((s) => ({ ...s, days: s.days.map((d, j) => (j < 5 ? { ...d, enabled: s.days[i].enabled, start: s.days[i].start, end: s.days[i].end } : d)) }))
  const tzs = timezoneOptions(state.timezone)

  return (
    <div className="space-y-5">
      <Card>
        <CardHeader
          title="Weekly schedule"
          description="Outside these hours, customers get your away message."
          action={<Switch label={t("Use business hours")} checked={!!state.enabled} onCheckedChange={(v) => setState((s) => ({ ...s, enabled: v }))} />}
        />
        <CardBody className={cn("space-y-4 transition-opacity", !state.enabled && "pointer-events-none opacity-50")}>
          <Field label="Timezone" className="max-w-sm">
            <Select value={state.timezone} onChange={(e) => setState((s) => ({ ...s, timezone: e.target.value }))}>
              {tzs.map((tz) => (
                <option key={tz.value} value={tz.value}>
                  {tz.label}
                </option>
              ))}
            </Select>
          </Field>
          <ul className="divide-y divide-border rounded-xl border border-border">
            {state.days.map((d, i) => (
              <motion.li
                key={d.day}
                initial={{ opacity: 0, x: -6 }}
                animate={{ opacity: 1, x: 0 }}
                transition={{ delay: i * 0.03 }}
                className="flex flex-wrap items-center gap-3 px-4 py-3"
              >
                <Switch label={t("Open on {day}", { day: t(dayName(d.day)) })} checked={d.enabled} onCheckedChange={(v) => setDay(i, { enabled: v })} />
                <span className="w-24 text-sm font-medium capitalize">{t(dayName(d.day))}</span>
                {d.enabled ? (
                  <div className="flex items-center gap-2">
                    <Input type="time" value={d.start} onChange={(e) => setDay(i, { start: e.target.value })} className="h-9 w-32" aria-label={t("{day} opens", { day: t(dayName(d.day)) })} />
                    <span className="text-sm text-muted">{t("to")}</span>
                    <Input type="time" value={d.end} onChange={(e) => setDay(i, { end: e.target.value })} className="h-9 w-32" aria-label={t("{day} closes", { day: t(dayName(d.day)) })} />
                  </div>
                ) : (
                  <span className="text-sm text-muted">{t("Closed")}</span>
                )}
                {i === 0 && (
                  <Button variant="ghost" size="sm" className="ml-auto" onClick={() => copyToWeekdays(0)}>
                    <Copy /> Apply to weekdays
                  </Button>
                )}
              </motion.li>
            ))}
          </ul>
        </CardBody>
      </Card>
      <Card>
        <CardHeader title="Away message" description="Sent once per conversation when someone writes outside your hours." />
        <CardBody>
          <Textarea
            value={state.away_message ?? ""}
            onChange={(e) => setState((s) => ({ ...s, away_message: e.target.value }))}
            placeholder="Thanks for reaching out! We're closed right now and will reply when we're back."
            maxLength={1024}
          />
        </CardBody>
      </Card>
      <div className="flex justify-end">
        <Button loading={save.isPending} onClick={() => save.mutate(state)}>
          <Save /> Save business hours
        </Button>
      </div>
    </div>
  )
}

export function BusinessHoursView() {
  const q = useQuery({ queryKey: ["business-hours"], queryFn: businessHoursApi.get })
  return (
    <>
      <PageHeader title="Business hours" description="Set when your team is available to reply." />
      {q.isLoading ? (
        <Skeleton className="h-96 rounded-[var(--radius-lg)]" />
      ) : q.error ? (
        <ErrorState error={q.error} onRetry={() => q.refetch()} />
      ) : (
        <Editor key={q.dataUpdatedAt} initial={normalize(q.data)} />
      )}
    </>
  )
}
