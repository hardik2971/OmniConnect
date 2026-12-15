"use client"

import { useState } from "react"
import { useRouter, useSearchParams } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { ImageOff, Trash2 } from "lucide-react"
import { adsApi } from "@/api/ads.api"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Card, CardBody } from "@/components/ui/card"
import { Select } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { confirm } from "@/components/shared/confirm"
import { PageHeader } from "@/components/shared/page-header"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { budgetText, DAYS, DeliveryBadge, FigureLine, OnOffSwitch, useCanSpend } from "@/components/ads/ads-shared"
import { useMutate } from "@/hooks/use-mutate"
import { countryName } from "@/lib/countries"
import { useI18n, useT } from "@/lib/i18n"
import { formatDate, humanize } from "@/lib/utils"

export function AdCampaignView() {
  const t = useT()
  const language = useI18n((s) => s.language)
  const router = useRouter()
  const id = useSearchParams().get("id") ?? ""
  const [days, setDays] = useState(30)
  const canSpend = useCanSpend()
  const q = useQuery({ queryKey: ["ads", "campaign", id, days], queryFn: () => adsApi.campaign(id, days), enabled: !!id })
  const remove = useMutate(() => adsApi.remove(id), { success: "Campaign deleted", invalidate: [["ads"]], onSuccess: () => router.replace("/campaigns/ads") })
  const c = q.data
  const currency = c?.account.currency ?? "USD"
  const budget = c ? budgetText(c.daily_budget, c.lifetime_budget, currency, t) : null

  if (!id) return <EmptyState title="No campaign chosen" description="Open one from the list." />
  return (
    <>
      <PageHeader
        back="/campaigns/ads"
        title={c?.name ?? "Ad campaign"}
        description={c ? [c.account.name, budget, c.created_at && t("made {date}", { date: formatDate(c.created_at) })].filter(Boolean).join(", ") : undefined}
        actions={
          c && (
            <>
              <DeliveryBadge status={c.status} />
              {canSpend && (
                <>
                  <OnOffSwitch id={c.id} name={c.name} isOn={c.is_on} budget={budget} />
                  <Button
                    variant="outline"
                    size="sm"
                    loading={remove.isPending}
                    onClick={async () => {
                      if (await confirm({ title: t("Delete {name}?", { name: c.name }), description: "It is deleted at Meta too, with its ad sets and ads. This can't be undone.", danger: true, confirmLabel: "Delete" })) remove.mutate(undefined)
                    }}
                  >
                    <Trash2 /> Delete
                  </Button>
                </>
              )}
              <div className="w-36">
                <Select aria-label="Period" className="h-9" value={days} onChange={(e) => setDays(Number(e.target.value))}>
                  {DAYS.map((d) => (
                    <option key={d.value} value={d.value}>
                      {d.label}
                    </option>
                  ))}
                </Select>
              </div>
            </>
          )
        }
      />
      {q.isLoading ? (
        <div className="space-y-4">
          <Skeleton className="h-40" />
          <Skeleton className="h-40" />
        </div>
      ) : q.error ? (
        <ErrorState error={q.error} onRetry={() => q.refetch()} />
      ) : !c?.ad_sets.length ? (
        <Card>
          <EmptyState title="No ad sets yet" description="Add one in Meta Ads Manager." />
        </Card>
      ) : (
        <div className="space-y-6">
          {c.special_ad_categories.length > 0 && <Badge tone="info">{c.special_ad_categories.map((x) => humanize(x.toLowerCase())).join(", ")}</Badge>}
          {c.ad_sets.map((s) => {
            const sBudget = budgetText(s.daily_budget, s.lifetime_budget, currency, t)
            return (
              <Card key={s.id}>
                <CardBody className="space-y-4">
                  <div className="flex flex-wrap items-start gap-3">
                    <div className="min-w-0 flex-1">
                      <h2 className="truncate font-semibold">{s.name}</h2>
                      <p className="text-sm text-muted">
                        {[sBudget, s.countries.map((x) => countryName(x, language)).join(", "), s.age_min ? t("age {from} to {to}", { from: s.age_min, to: s.age_max && s.age_max < 65 ? s.age_max : "65+" }) : null].filter(Boolean).join(", ")}
                      </p>
                    </div>
                    <DeliveryBadge status={s.status} />
                    {canSpend && <OnOffSwitch id={s.id} name={s.name} isOn={s.is_on} budget={sBudget} />}
                  </div>
                  <FigureLine f={s.figures} currency={currency} />
                  <ul className="divide-y divide-border border-t border-border">
                    {s.ads.map((ad) => (
                      <li key={ad.id} className="flex flex-col gap-3 py-4 sm:flex-row">
                        {ad.thumbnail_url ? (
                          // eslint-disable-next-line @next/next/no-img-element
                          <img src={ad.thumbnail_url} alt="" className="size-20 shrink-0 rounded-lg border border-border object-cover" />
                        ) : (
                          <span className="flex size-20 shrink-0 items-center justify-center rounded-lg bg-surface-2 text-muted">
                            <ImageOff className="size-5" />
                          </span>
                        )}
                        <div className="min-w-0 flex-1 space-y-2">
                          <div className="flex flex-wrap items-center gap-2">
                            <h3 className="min-w-0 flex-1 truncate font-sans text-sm font-medium">{ad.title ?? ad.name}</h3>
                            <DeliveryBadge status={ad.status} />
                            {canSpend && <OnOffSwitch id={ad.id} name={ad.name} isOn={ad.is_on} />}
                          </div>
                          {ad.body && <p className="line-clamp-2 text-sm text-muted">{ad.body}</p>}
                          <FigureLine f={ad.figures} currency={currency} />
                        </div>
                      </li>
                    ))}
                    {s.ads.length === 0 && <li className="py-4 text-sm text-muted">{t("No ads in this ad set.")}</li>}
                  </ul>
                </CardBody>
              </Card>
            )
          })}
        </div>
      )}
    </>
  )
}
