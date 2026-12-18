"use client"

import { useEffect, useState } from "react"
import Link from "next/link"
import { useSearchParams } from "next/navigation"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import { motion } from "framer-motion"
import { CalendarClock, Check, Info, Minus } from "lucide-react"
import { toast } from "sonner"
import { Badge } from "@/components/ui/badge"
import { Button, buttonClass } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Skeleton } from "@/components/ui/skeleton"
import { Tabs } from "@/components/ui/tabs"
import { PageHeader } from "@/components/shared/page-header"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { confirm } from "@/components/shared/confirm"
import { BillingNav } from "@/components/billing/billing-nav"
import { startCheckout } from "@/components/billing/checkout"
import { cycleLabel } from "@/components/billing/labels"
import {
  billingApi,
  formatMinor,
  subscriptionsApi,
  type BillingCycle,
  type CurrentSubscription,
  type PlanTier,
  type TierCurrency,
  type TiersResponse,
} from "@/api/billing.api"
import { errorMessage } from "@/lib/http"
import { T, translate } from "@/lib/i18n"
import { cn, formatDate, formatNumber } from "@/lib/utils"

/** Why a tier can't be picked right now (null = it can). Mirrors the API's switch rules. */
function blockedReason(tier: PlanTier, cycle: BillingCycle, sub: CurrentSubscription | null | undefined, currency: TierCurrency): string | null {
  if (!tier.prices[cycle]?.[currency]?.purchasable) return null // shown as "Contact us" instead
  if (!sub) return null
  if (sub.provider === "shopify") return "Your plan is billed through Shopify. Change it from the Shopify app in your store admin."
  if (sub.pending_change || sub.scheduled_change) return "A plan switch is already scheduled. See Your plan."
  if (sub.cancel_at_cycle_end) return "Your plan is cancelled. You can pick a new one after it ends."
  if (sub.billing_cycle === "annual" && cycle === "monthly") return "Yearly plans can't switch to monthly. Cancel your plan, then choose Monthly once the year ends."
  return null
}

const limitValue = (v: number | null | undefined) => (v === null || v === undefined ? "Unlimited" : v === 0 ? "—" : formatNumber(v))

function TierCard({
  tier,
  cycle,
  currency,
  current,
  rankOfCurrent,
  blocked,
  busy,
  contactUrl,
  highlighted,
  onPick,
}: {
  tier: PlanTier
  cycle: BillingCycle
  currency: TierCurrency
  current: boolean
  rankOfCurrent: number
  blocked: string | null
  busy: boolean
  contactUrl: string | null
  highlighted: boolean
  onPick: () => void
}) {
  const price = tier.prices[cycle]?.[currency]
  const monthly = tier.prices.monthly?.[currency]?.amount
  const annual = cycle === "annual"
  const saving = annual && price?.amount && monthly ? Math.round((1 - price.amount / (monthly * 12)) * 100) : 0
  const onSale = !!price?.purchasable && price.amount !== null
  const verb = rankOfCurrent === 0 ? "Choose" : tier.rank > rankOfCurrent ? "Upgrade to" : tier.rank < rankOfCurrent ? "Move to" : "Switch to"
  return (
    <div
      id={highlighted ? "selected-plan" : undefined}
      className={cn(
        "relative flex h-full flex-col rounded-[var(--radius-xl)] border bg-surface p-6 shadow-soft",
        current ? "border-primary shadow-lift" : "border-border",
        highlighted && "border-primary ring-2 ring-primary/40",
      )}
    >
      <div className="flex flex-wrap items-center gap-2">
        <h3 className="text-xl font-semibold">{tier.name}</h3>
        {current && (
          <Badge tone="primary">
            <T>Current plan</T>
          </Badge>
        )}
        {onSale && saving > 0 && <Badge tone="success">{translate("Save {n}%", { n: saving })}</Badge>}
        {highlighted && (
          <Badge tone="accent">
            <T>Your pick</T>
          </Badge>
        )}
      </div>
      {tier.description && <p className="mt-2 min-h-10 text-sm text-muted">{tier.description}</p>}
      <div className="mt-5 flex items-baseline gap-1">
        {onSale ? (
          <>
            <span className="font-display text-[38px] font-semibold leading-none tabular-nums">{formatMinor(price.amount, currency)}</span>
            <span className="text-sm text-muted">/ {annual ? translate("year") : translate("month")}</span>
          </>
        ) : (
          <span className="font-display text-[28px] font-semibold leading-none">
            <T>Contact us</T>
          </span>
        )}
      </div>
      <p className="mt-1 min-h-4 text-xs text-muted">
        {onSale
          ? `${annual ? translate("{amount} a month, billed yearly", { amount: formatMinor(Math.round((price.amount ?? 0) / 12), currency) }) : translate("Billed monthly")}${currency === "INR" ? translate(", plus GST") : ""}`
          : translate("Not on sale online yet. Ask us for a price.")}
      </p>
      <ul className="my-6 flex-1 space-y-2.5 text-sm">
        {tier.highlights.map((f) => (
          <li key={f.label} className="flex gap-2">
            <Check className="mt-0.5 size-4 shrink-0 text-primary" />
            <span>{f.label}</span>
          </li>
        ))}
      </ul>
      {current ? (
        <Badge tone="primary" className="justify-center py-2 text-sm">
          <T>Your current plan</T>
        </Badge>
      ) : !onSale ? (
        contactUrl ? (
          <a href={contactUrl} target="_blank" rel="noreferrer" className={buttonClass("outline", "md", "w-full")}>
            <T>Contact us</T>
          </a>
        ) : (
          <p className="rounded-[var(--radius-md)] bg-surface-2 py-2 text-center text-sm text-muted">
            <T>Contact support to get this plan</T>
          </p>
        )
      ) : (
        <>
          <Button variant={tier.rank > rankOfCurrent ? "primary" : "outline"} loading={busy} disabled={!!blocked} onClick={onPick} className="w-full">
            {translate(verb)} {tier.name}
          </Button>
          {blocked && <p className="mt-2 text-xs text-muted">{translate(blocked)}</p>}
        </>
      )}
    </div>
  )
}

/** Every limit, feature and channel side by side. */
function CompareTable({ data, currentPlan }: { data: TiersResponse; currentPlan: string | null }) {
  const { tiers, labels } = data
  const head = (
    <tr className="border-b border-border text-left">
      <th className="py-2 pr-4 font-medium text-muted">
        <T>Included</T>
      </th>
      {tiers.map((t) => (
        <th key={t.plan_name} className={cn("px-3 py-2 text-center font-semibold", t.plan_name === currentPlan && "text-primary")}>
          {t.name}
        </th>
      ))}
    </tr>
  )
  const section = (title: string) => (
    <tr>
      <td colSpan={tiers.length + 1} className="pb-1 pt-5 text-xs font-medium text-muted">
        <T>{title}</T>
      </td>
    </tr>
  )
  const yes = (on: boolean) => (on ? <Check className="mx-auto size-4 text-primary" aria-label={translate("Included")} /> : <Minus className="mx-auto size-4 text-muted" aria-label={translate("Not included")} />)
  return (
    <Card className="mt-8">
      <CardHeader title="Compare plans" description="Every limit and feature, plan by plan." />
      <CardBody className="overflow-x-auto">
        <table className="w-full min-w-[560px] text-sm">
          <thead>{head}</thead>
          <tbody>
            {section("Limits")}
            {Object.entries(labels.limits).map(([key, label]) => (
              <tr key={key} className="border-b border-border/60">
                <td className="py-2 pr-4">{translate(label)}</td>
                {tiers.map((t) => (
                  <td key={t.plan_name} className="px-3 py-2 text-center tabular-nums">
                    {translate(limitValue(t.limits[key]))}
                  </td>
                ))}
              </tr>
            ))}
            {section("Channels")}
            {Object.entries(labels.channels).map(([key, label]) => (
              <tr key={key} className="border-b border-border/60">
                <td className="py-2 pr-4">{translate(label)}</td>
                {tiers.map((t) => (
                  <td key={t.plan_name} className="px-3 py-2">
                    {yes(t.channel_types.includes(key))}
                  </td>
                ))}
              </tr>
            ))}
            {section("Features")}
            {Object.entries(labels.features).map(([key, label]) => (
              <tr key={key} className="border-b border-border/60">
                <td className="py-2 pr-4">{translate(label)}</td>
                {tiers.map((t) => (
                  <td key={t.plan_name} className="px-3 py-2">
                    {yes(!!t.features[key])}
                  </td>
                ))}
              </tr>
            ))}
          </tbody>
        </table>
      </CardBody>
    </Card>
  )
}

export function SwitchPlanView() {
  const search = useSearchParams()
  const wantedPlan = (search.get("plan") ?? "").toLowerCase()
  const wantedCycleRaw = (search.get("cycle") ?? "").toLowerCase()
  const wantedCycle = wantedCycleRaw === "yearly" ? "annual" : wantedCycleRaw
  const qc = useQueryClient()
  const tiers = useQuery({ queryKey: ["subscription", "tiers"], queryFn: subscriptionsApi.tiers })
  const current = useQuery({ queryKey: ["subscription", "current"], queryFn: subscriptionsApi.current })
  const details = useQuery({ queryKey: ["billing", "details"], queryFn: billingApi.details })
  const [creemCurrency, setCreemCurrency] = useState<"USD" | "EUR">("USD")
  const [cycleChoice, setCycle] = useState<BillingCycle | null>(null)
  const [busy, setBusy] = useState<string | null>(null)

  const sub = current.data
  const cycle: BillingCycle = cycleChoice ?? (wantedCycle === "annual" || wantedCycle === "monthly" ? wantedCycle : (sub?.billing_cycle ?? "monthly"))
  const provider = sub?.provider ?? details.data?.checkout_provider
  const currency: TierCurrency = sub?.currency
    ? (sub.currency.toUpperCase() as TierCurrency)
    : provider === "razorpay"
      ? "INR"
      : provider === "shopify"
        ? ((details.data?.checkout_currency as TierCurrency | null) ?? "USD")
        : creemCurrency
  const needsDetails = provider !== "shopify" && !!details.data && !details.data.billing_info
  const list = tiers.data?.tiers ?? []
  const currentPlan = tiers.data?.current_plan ?? null
  const currentTier = sub ? list.find((t) => t.plan_name === sub.plan_name) : undefined
  const rankOfCurrent = currentTier?.rank ?? 0

  const pick = async (tier: PlanTier) => {
    const name = `${tier.name} ${cycleLabel(cycle)}`
    if (sub) {
      let preview
      try {
        preview = await subscriptionsApi.changePreview({ plan_name: tier.plan_name, billing_cycle: cycle })
      } catch (e) {
        toast.error(translate(errorMessage(e)))
        return
      }
      if (preview.blocked) {
        const over = preview.over_limits.map((o) => `${translate(o.label)}: ${formatNumber(o.used)} / ${formatNumber(o.limit)}`).join(", ")
        toast.error(`${translate("Your workspace uses more than {plan} allows", { plan: tier.name })}: ${over}. ${translate("Remove the extra ones, then switch.")}`)
        return
      }
      const lost = preview.lost_features.map((f) => translate(f.label)).join(", ")
      const when =
        preview.effective === "now"
          ? translate("It starts now. The difference for the rest of this billing period is charged today.")
          : `${currentTier?.name ? translate("Your {plan} plan stays active until", { plan: currentTier.name }) : translate("Your current plan stays active until")} ${formatDate(sub.current_end)}. ${translate("{plan} starts when that billing period ends and is billed from then. Nothing is prorated and nothing is charged today.", { plan: name })}`
      const ok = await confirm({
        title: translate("Switch to {plan}?", { plan: name }),
        description:
          when +
          (lost ? ` ${translate("You'll lose")}: ${lost}.` : "") +
          (sub.provider === "razorpay" ? ` ${translate("You'll authorise the new plan's payment next.")}` : ""),
        confirmLabel: preview.effective === "now" ? "Upgrade now" : "Schedule switch",
      })
      if (!ok) return
    }
    const key = `${tier.plan_name}-${cycle}`
    setBusy(key)
    try {
      const body = { plan_name: tier.plan_name, billing_cycle: cycle, ...(provider === "creem" ? { currency: currency as "USD" | "EUR" } : {}) }
      const res = sub ? await subscriptionsApi.change(body) : await subscriptionsApi.subscribe(body)
      const outcome = await startCheckout(res, { email: details.data?.contact?.email, name: details.data?.contact?.name })
      if (outcome === "redirected") return
      if (outcome === "dismissed") toast.info(translate("Checkout closed. You can finish paying from Your plan."))
      else if (sub && res.effective === "now") toast.success(translate("You're now on {plan}", { plan: name }))
      else if (sub) toast.success(translate("Switch to {plan} scheduled for {date}", { plan: name, date: formatDate(res.starts_at ?? sub.current_end) }))
      else toast.success(translate("You're now on {plan}", { plan: name }))
      qc.invalidateQueries({ queryKey: ["subscription"] })
    } catch (e) {
      toast.error(translate(errorMessage(e)))
    } finally {
      setBusy(null)
    }
  }

  const loading = tiers.isLoading || current.isLoading || details.isLoading
  const error = tiers.error ?? current.error ?? details.error
  const loaded = list.length > 0
  useEffect(() => {
    if (loaded && wantedPlan) document.getElementById("selected-plan")?.scrollIntoView({ behavior: "smooth", block: "center" })
  }, [loaded, wantedPlan])

  return (
    <>
      <PageHeader title="Billing" description="Pick the plan that fits how your team talks to customers." />
      <BillingNav />
      {loading ? (
        <div className="grid grid-cols-1 gap-5 md:grid-cols-3">
          {[0, 1, 2].map((i) => (
            <Skeleton key={i} className="h-[480px] rounded-[var(--radius-xl)]" />
          ))}
        </div>
      ) : error ? (
        <ErrorState
          error={error}
          onRetry={() => {
            tiers.refetch()
            current.refetch()
            details.refetch()
          }}
        />
      ) : !list.length ? (
        <EmptyState title="No plans available" description="Plans will appear here once they're published." />
      ) : (
        <>
          <Card className="mb-6">
            <CardBody className="flex flex-col gap-3 text-sm lg:flex-row lg:items-center">
              <CalendarClock className="size-5 shrink-0 text-primary" />
              <p className="flex-1 text-muted">
                {sub ? (
                  <>
                    <T>You&apos;re on</T>{" "}
                    <span className="font-medium text-fg">
                      {currentTier?.name ?? sub.plan_name} {translate(cycleLabel(sub.billing_cycle))}
                    </span>
                    , <T>paid through</T> <span className="font-medium text-fg">{formatDate(sub.current_end)}</span>.{" "}
                    {sub.provider === "creem" ? (
                      <T>An upgrade starts at once and the difference is charged today. Other changes start when this billing period ends.</T>
                    ) : (
                      <T>A new plan takes effect when this billing period ends. Switches are not prorated.</T>
                    )}
                  </>
                ) : (
                  <>
                    {translate("Prices are in")} {currency}
                    {currency === "INR" ? translate(", billed through Razorpay (plus GST)") : provider === "creem" ? translate(", billed through Creem") : ""}.{" "}
                    {currentPlan && (
                      <>
                        <T>Your trial includes everything in</T> {list.find((t) => t.plan_name === currentPlan)?.name ?? currentPlan}.
                      </>
                    )}
                  </>
                )}
              </p>
              <div className="flex flex-wrap gap-2">
                <Tabs<BillingCycle>
                  size="sm"
                  value={cycle}
                  onChange={setCycle}
                  items={[
                    { value: "monthly", label: "Monthly" },
                    { value: "annual", label: "Yearly" },
                  ]}
                />
                {!sub && provider === "creem" && (
                  <Tabs<"USD" | "EUR">
                    size="sm"
                    value={creemCurrency}
                    onChange={setCreemCurrency}
                    items={[
                      { value: "USD", label: "USD" },
                      { value: "EUR", label: "EUR" },
                    ]}
                  />
                )}
              </div>
            </CardBody>
          </Card>
          {needsDetails && (
            <div className="mb-6 flex items-center gap-3 rounded-[var(--radius-lg)] border border-border bg-warning-soft p-4 text-sm">
              <Info className="size-4 shrink-0 text-warning" />
              <p className="flex-1">
                <T>Add your billing details before choosing a plan. They&apos;re printed on every invoice.</T>
              </p>
              <Link href="/billing/details" className={buttonClass("outline", "sm")}>
                <T>Add billing details</T>
              </Link>
            </div>
          )}
          <div className="grid grid-cols-1 gap-5 md:grid-cols-3">
            {list.map((t, i) => {
              const isCurrent = sub ? sub.plan_name === t.plan_name && sub.billing_cycle === cycle : false
              const blocked = needsDetails ? "Add your billing details first." : blockedReason(t, cycle, sub, currency)
              return (
                <motion.div key={t.plan_name} initial={{ opacity: 0, y: 16 }} animate={{ opacity: 1, y: 0 }} transition={{ delay: i * 0.07 }}>
                  <TierCard
                    tier={t}
                    cycle={cycle}
                    currency={currency}
                    current={isCurrent}
                    rankOfCurrent={rankOfCurrent}
                    blocked={blocked}
                    busy={busy === `${t.plan_name}-${cycle}`}
                    contactUrl={tiers.data?.contact_url ?? null}
                    highlighted={!isCurrent && !!wantedPlan && t.plan_name === wantedPlan}
                    onPick={() => pick(t)}
                  />
                </motion.div>
              )
            })}
          </div>
          {tiers.data && <CompareTable data={tiers.data} currentPlan={sub?.plan_name ?? currentPlan} />}
        </>
      )}
    </>
  )
}
