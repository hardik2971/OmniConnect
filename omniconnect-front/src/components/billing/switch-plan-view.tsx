"use client"

import { useEffect, useState } from "react"
import Link from "next/link"
import { useSearchParams } from "next/navigation"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import { motion } from "framer-motion"
import { CalendarClock, Check, Info } from "lucide-react"
import { toast } from "sonner"
import { Badge } from "@/components/ui/badge"
import { Button, buttonClass } from "@/components/ui/button"
import { Card, CardBody } from "@/components/ui/card"
import { Skeleton } from "@/components/ui/skeleton"
import { Tabs } from "@/components/ui/tabs"
import { PageHeader } from "@/components/shared/page-header"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { confirm } from "@/components/shared/confirm"
import { BillingNav } from "@/components/billing/billing-nav"
import { startCheckout } from "@/components/billing/checkout"
import { cycleLabel, planTitle } from "@/components/billing/labels"
import { billingApi, formatMinor, planPrice, subscriptionsApi, type CurrentSubscription, type SubscriptionPlan } from "@/api/billing.api"
import { errorMessage } from "@/lib/http"
import { T } from "@/lib/i18n"
import { cn, formatDate } from "@/lib/utils"

type Currency = "INR" | "USD" | "EUR"

/** Why a plan can't be picked right now (null = it can). Mirrors the API's switch rules. */
function blockedReason(plan: SubscriptionPlan, sub: CurrentSubscription | null | undefined, price: number | null, currency: Currency): string | null {
  if (price === null) return `Not available in ${currency} yet.`
  if (!sub) return null
  if (sub.provider === "shopify") return "Your plan is billed through Shopify. Change it from the Shopify app in your store admin."
  if (sub.pending_change || sub.scheduled_change) return "A plan switch is already scheduled. See Your plan."
  if (sub.cancel_at_cycle_end) return "Your plan is cancelled. You can pick a new one after it ends."
  if (sub.billing_cycle === "annual" && plan.billing_cycle === "monthly")
    return "Yearly plans can't switch to monthly. Cancel your plan, then choose Monthly once the year ends."
  return null
}

function PlanCard({
  plan,
  monthly,
  currency,
  current,
  blocked,
  busy,
  onPick,
  highlighted = false,
}: {
  plan: SubscriptionPlan
  monthly?: SubscriptionPlan
  currency: Currency
  current: boolean
  blocked: string | null
  busy: boolean
  onPick: () => void
  /** Preselected from the URL (?plan=pro&cycle=annual), e.g. coming from onboarding. */
  highlighted?: boolean
}) {
  const price = planPrice(plan, currency)
  const annual = plan.billing_cycle === "annual"
  const monthlyPrice = monthly ? planPrice(monthly, currency) : null
  const saving = annual && price && monthlyPrice ? Math.round((1 - price / (monthlyPrice * 12)) * 100) : 0
  return (
    <div
      id={highlighted ? "selected-plan" : undefined}
      className={cn(
        "relative flex h-full flex-col rounded-[var(--radius-xl)] border bg-surface p-6 shadow-soft",
        annual ? "border-primary shadow-lift" : "border-border",
        highlighted && "border-primary ring-2 ring-primary/40",
      )}
    >
      <div className="flex flex-wrap items-center gap-2">
        <h3 className="text-xl font-semibold">{planTitle(plan.plan_name)}</h3>
        <Badge tone={annual ? "primary" : "neutral"}>{cycleLabel(plan.billing_cycle)}</Badge>
        {saving > 0 && <Badge tone="success">Save {saving}%</Badge>}
        {highlighted && <Badge tone="accent">Your pick</Badge>}
      </div>
      <div className="mt-5 flex items-baseline gap-1">
        <span className="font-display text-[38px] font-semibold leading-none tabular-nums">{price === null ? "—" : formatMinor(price, currency)}</span>
        {price !== null && <span className="text-sm text-muted">/ {annual ? "year" : "month"}</span>}
      </div>
      <p className="mt-1 min-h-4 text-xs text-muted">
        {price === null ? "" : annual ? `${formatMinor(Math.round(price / 12), currency)} a month, billed yearly` : "Billed monthly"}
        {price !== null && currency === "INR" ? ", plus GST" : ""}
      </p>
      <ul className="my-6 flex-1 space-y-2.5 text-sm">
        {(plan.feature_highlights ?? []).map((f) => (
          <li key={f.label} className="flex gap-2">
            <Check className="mt-0.5 size-4 shrink-0 text-primary" />
            <span>
              <span className="font-medium">{f.label}</span>
              {f.description && <span className="block text-xs text-muted">{f.description}</span>}
            </span>
          </li>
        ))}
      </ul>
      {current ? (
        <Badge tone="primary" className="justify-center py-2 text-sm">
          Your current plan
        </Badge>
      ) : (
        <>
          <Button variant={annual ? "primary" : "outline"} loading={busy} disabled={!!blocked} onClick={onPick} className="w-full">
            Choose {planTitle(plan.plan_name)} {cycleLabel(plan.billing_cycle)}
          </Button>
          {blocked && <p className="mt-2 text-xs text-muted">{blocked}</p>}
        </>
      )}
    </div>
  )
}

export function SwitchPlanView() {
  const search = useSearchParams()
  const wantedPlan = (search.get("plan") ?? "").toLowerCase()
  const wantedCycleRaw = (search.get("cycle") ?? "").toLowerCase()
  const wantedCycle = wantedCycleRaw === "yearly" ? "annual" : wantedCycleRaw
  const qc = useQueryClient()
  const plans = useQuery({ queryKey: ["plans"], queryFn: subscriptionsApi.plans })
  const current = useQuery({ queryKey: ["subscription", "current"], queryFn: subscriptionsApi.current })
  const details = useQuery({ queryKey: ["billing", "details"], queryFn: billingApi.details })
  const [creemCurrency, setCreemCurrency] = useState<"USD" | "EUR">("USD")
  const [busy, setBusy] = useState<string | null>(null)

  const sub = current.data
  const provider = sub?.provider ?? details.data?.checkout_provider
  const currency: Currency = sub?.currency
    ? (sub.currency.toUpperCase() as Currency)
    : provider === "razorpay"
      ? "INR"
      : provider === "shopify"
        ? ((details.data?.checkout_currency as Currency | null) ?? "USD")
        : creemCurrency
  const needsDetails = provider !== "shopify" && !!details.data && !details.data.billing_info

  const pick = async (plan: SubscriptionPlan) => {
    const name = `${planTitle(plan.plan_name)} ${cycleLabel(plan.billing_cycle)}`
    if (sub) {
      const ok = await confirm({
        title: `Switch to ${name}?`,
        description:
          `Your ${planTitle(sub.plan_name)} ${cycleLabel(sub.billing_cycle)} plan stays active until ${formatDate(sub.current_end)}. ` +
          `${name} starts when that billing period ends and is billed from then. Nothing is prorated and nothing is charged today.` +
          (sub.provider === "razorpay" ? " You'll authorise the new plan's payment next." : ""),
        confirmLabel: "Schedule switch",
      })
      if (!ok) return
    }
    const key = `${plan.plan_name}-${plan.billing_cycle}`
    setBusy(key)
    try {
      const body = { plan_name: plan.plan_name, billing_cycle: plan.billing_cycle, ...(provider === "creem" ? { currency: currency as "USD" | "EUR" } : {}) }
      const res = sub ? await subscriptionsApi.change(body) : await subscriptionsApi.subscribe(body)
      const outcome = await startCheckout(res, { email: details.data?.contact?.email, name: details.data?.contact?.name })
      if (outcome === "redirected") return
      if (outcome === "dismissed") toast.info("Checkout closed. You can finish paying from Your plan.")
      else if (sub) toast.success(`Switch to ${name} scheduled for ${formatDate(sub.current_end)}`)
      else toast.success(`You're now on ${name}`)
      qc.invalidateQueries({ queryKey: ["subscription"] })
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setBusy(null)
    }
  }

  const loading = plans.isLoading || current.isLoading || details.isLoading
  const error = plans.error ?? current.error ?? details.error
  const rows = plans.data ?? []
  const loaded = rows.length > 0
  useEffect(() => {
    if (loaded && wantedPlan) document.getElementById("selected-plan")?.scrollIntoView({ behavior: "smooth", block: "center" })
  }, [loaded, wantedPlan])

  return (
    <>
      <PageHeader title="Billing" description="Pick the plan that fits how your team uses WhatsApp." />
      <BillingNav />
      {loading ? (
        <div className="grid grid-cols-1 gap-5 md:grid-cols-2">
          {[0, 1].map((i) => (
            <Skeleton key={i} className="h-[440px] rounded-[var(--radius-xl)]" />
          ))}
        </div>
      ) : error ? (
        <ErrorState
          error={error}
          onRetry={() => {
            plans.refetch()
            current.refetch()
            details.refetch()
          }}
        />
      ) : !rows.length ? (
        <EmptyState title="No plans available" description="Plans will appear here once they're published." />
      ) : (
        <>
          <Card className="mb-6">
            <CardBody className="flex flex-col gap-3 text-sm sm:flex-row sm:items-center">
              <CalendarClock className="size-5 shrink-0 text-primary" />
              <p className="flex-1 text-muted">
                {sub ? (
                  <>
                    You&apos;re on{" "}
                    <span className="font-medium text-fg">
                      {planTitle(sub.plan_name)} {cycleLabel(sub.billing_cycle)}
                    </span>
                    , paid through <span className="font-medium text-fg">{formatDate(sub.current_end)}</span>. A new plan takes effect when this billing period ends. Switches
                    are not prorated.
                  </>
                ) : (
                  <>
                    Prices are in {currency}
                    {currency === "INR" ? ", billed through Razorpay (plus GST)" : provider === "creem" ? ", billed through Creem" : ""}. Switching plans later takes effect at the end of
                    the billing period and is not prorated.
                  </>
                )}
              </p>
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
            </CardBody>
          </Card>
          {needsDetails && (
            <div className="mb-6 flex items-center gap-3 rounded-[var(--radius-lg)] border border-border bg-warning-soft p-4 text-sm">
              <Info className="size-4 shrink-0 text-warning" />
              <p className="flex-1">Add your billing details before choosing a plan. They&apos;re printed on every invoice.</p>
              <Link href="/billing/details" className={buttonClass("outline", "sm")}>
                <T>Add billing details</T>
              </Link>
            </div>
          )}
          <div className="grid grid-cols-1 gap-5 md:grid-cols-2">
            {rows.map((p, i) => {
              const price = planPrice(p, currency)
              const isCurrent = sub?.plan_name === p.plan_name && sub?.billing_cycle === p.billing_cycle
              const blocked = needsDetails ? "Add your billing details first." : blockedReason(p, sub, price, currency)
              return (
                <motion.div key={`${p.plan_name}-${p.billing_cycle}`} initial={{ opacity: 0, y: 16 }} animate={{ opacity: 1, y: 0 }} transition={{ delay: i * 0.07 }}>
                  <PlanCard
                    plan={p}
                    monthly={rows.find((r) => r.plan_name === p.plan_name && r.billing_cycle === "monthly")}
                    currency={currency}
                    current={isCurrent}
                    blocked={blocked}
                    busy={busy === `${p.plan_name}-${p.billing_cycle}`}
                    onPick={() => pick(p)}
                    highlighted={
                      !isCurrent &&
                      !!wantedPlan &&
                      p.plan_name.toLowerCase() === wantedPlan &&
                      (!wantedCycle || p.billing_cycle === wantedCycle)
                    }
                  />
                </motion.div>
              )
            })}
          </div>
        </>
      )}
    </>
  )
}
