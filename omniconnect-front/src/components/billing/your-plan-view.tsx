"use client"

import Link from "next/link"
import { useQuery } from "@tanstack/react-query"
import { motion } from "framer-motion"
import { CalendarClock, Check, CreditCard, ExternalLink, Sparkles, X } from "lucide-react"
import { toast } from "sonner"
import { Badge, StatusBadge } from "@/components/ui/badge"
import { Button, buttonClass } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Progress } from "@/components/ui/progress"
import { Skeleton } from "@/components/ui/skeleton"
import { PageHeader } from "@/components/shared/page-header"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { Stagger, StaggerItem } from "@/components/shared/motion"
import { confirm } from "@/components/shared/confirm"
import { BillingNav } from "@/components/billing/billing-nav"
import { cycleLabel, planTitle } from "@/components/billing/labels"
import { formatMinor, planPrice, subscriptionsApi, type PaymentMethod } from "@/api/billing.api"
import { useMutate } from "@/hooks/use-mutate"
import { errorMessage } from "@/lib/http"
import { T, translate, useT } from "@/lib/i18n"
import { formatDate, formatNumber, humanize } from "@/lib/utils"

const PROVIDER_LABEL: Record<string, string> = { razorpay: "Razorpay", creem: "Creem", shopify: "Shopify" }

async function openCreemPortal() {
  try {
    const { url } = await subscriptionsApi.portal()
    window.open(url, "_blank", "noopener")
  } catch (e) {
    toast.error(translate(errorMessage(e)))
  }
}

function PlanHero() {
  const current = useQuery({ queryKey: ["subscription", "current"], queryFn: subscriptionsApi.current })
  const access = useQuery({ queryKey: ["subscription", "access"], queryFn: subscriptionsApi.access })
  const plans = useQuery({ queryKey: ["plans"], queryFn: subscriptionsApi.plans })
  const cancel = useMutate(() => subscriptionsApi.cancel({ cancel_at_cycle_end: true }), {
    success: "Your plan will end at the close of this billing period",
    invalidate: [["subscription"]],
  })
  const cancelChange = useMutate(() => subscriptionsApi.cancelChange(), { success: "Plan change discarded", invalidate: [["subscription"]] })
  const t = useT()

  if (current.isLoading) return <Skeleton className="h-48 rounded-[var(--radius-lg)]" />
  if (current.error) return <ErrorState error={current.error} onRetry={() => current.refetch()} />
  const sub = current.data
  if (!sub) {
    const a = access.data
    return (
      <Card>
        <EmptyState
          icon={<Sparkles />}
          title={a?.is_trial ? t(a.trial_days_left === 1 ? "You're on a free trial: {n} day left" : "You're on a free trial: {n} days left", { n: a.trial_days_left }) : "You're not on a paid plan"}
          description={
            a?.is_trial
              ? t("Your trial ends on {date}. Choose a plan to keep sending campaigns and replying from the inbox after that.", { date: formatDate(a.trial_ends_at) })
              : "Choose a plan to keep sending campaigns and replying from the inbox."
          }
          action={
            <Link href="/billing/switch-plan" className={buttonClass("primary", "md")}>
              <T>See plans</T>
            </Link>
          }
        />
      </Card>
    )
  }

  const plan = plans.data?.find((p) => p.plan_name === sub.plan_name && p.billing_cycle === sub.billing_cycle)
  const price = plan ? planPrice(plan, sub.currency) : null
  const scheduled = sub.scheduled_change
  const pending = sub.pending_change
  const live = sub.status === "active" || sub.status === "authenticated"
  return (
    <Card className="overflow-hidden">
      <div className="lagoon-pattern relative p-6 text-white">
        <div className="flex flex-col gap-5 sm:flex-row sm:items-end sm:justify-between">
          <div>
            <div className="flex flex-wrap items-center gap-2">
              <StatusBadge status={sub.status} className="bg-white/15 text-white" />
              {sub.cancel_at_cycle_end && <Badge tone="warning">{t("Ends {date}", { date: formatDate(sub.current_end) })}</Badge>}
              {scheduled && (
                <Badge tone="accent">
                  {t("Switching to {plan} on {date}", {
                    plan: `${scheduled.plan_name && scheduled.plan_name !== sub.plan_name ? `${planTitle(scheduled.plan_name)} ` : ""}${t(cycleLabel(scheduled.billing_cycle))}`,
                    date: formatDate(scheduled.starts_at),
                  })}
                </Badge>
              )}
            </div>
            <motion.h2 initial={{ opacity: 0, y: 6 }} animate={{ opacity: 1, y: 0 }} className="mt-3 text-[32px] font-semibold leading-none">
              {planTitle(sub.plan_name)} {t(cycleLabel(sub.billing_cycle))}
            </motion.h2>
            <p className="mt-2 text-sm text-lagoon-fg/80">
              {price !== null ? t(sub.billing_cycle === "annual" ? "{amount} per year" : "{amount} per month", { amount: formatMinor(price, sub.currency) }) : t(cycleLabel(sub.billing_cycle))}
              {sub.currency === "INR" && price !== null ? ` ${t("plus GST")}` : ""}
              {` · ${t("Billed through {provider}", { provider: PROVIDER_LABEL[sub.provider] ?? humanize(sub.provider) })}`}
            </p>
          </div>
          <div className="flex flex-wrap gap-2">
            {sub.provider !== "shopify" && (
              <Link href="/billing/switch-plan" className={buttonClass("primary", "md")}>
                <T>Change plan</T>
              </Link>
            )}
            {sub.provider === "creem" && (
              <Button variant="secondary" onClick={openCreemPortal}>
                <ExternalLink /> Manage payment
              </Button>
            )}
          </div>
        </div>
      </div>
      <CardBody className="space-y-3 text-sm">
        <div className="flex flex-wrap items-center gap-x-8 gap-y-3">
          <span className="flex items-center gap-2 text-muted">
            <CalendarClock className="size-4" />
            {sub.cancel_at_cycle_end ? t("Access until") : t("Current period")}{" "}
            <span className="font-medium text-fg">
              {sub.current_start && !sub.cancel_at_cycle_end ? `${formatDate(sub.current_start)} – ` : ""}
              {formatDate(sub.current_end)}
            </span>
          </span>
          {!sub.cancel_at_cycle_end && sub.charge_at && (
            <span className="text-muted">
              {t("Next charge")} <span className="font-medium text-fg">{formatDate(sub.charge_at)}</span>
            </span>
          )}
          <div className="ml-auto flex gap-2">
            {live && !sub.cancel_at_cycle_end && (
              <Button
                variant="ghost"
                size="sm"
                className="text-danger"
                loading={cancel.isPending}
                onClick={async () => {
                  if (await confirm({ title: "Cancel your subscription?", description: t("You keep access until {date}, the end of the current billing period.", { date: formatDate(sub.current_end) }), danger: true, confirmLabel: "Cancel plan" }))
                    cancel.mutate(undefined)
                }}
              >
                Cancel plan
              </Button>
            )}
          </div>
        </div>
        {scheduled && (
          <p className="rounded-lg bg-surface-2 p-3 text-muted">
            {t("Your plan switches to")} <span className="font-medium text-fg">{t(cycleLabel(scheduled.billing_cycle))}</span>{" "}
            {t("on {date}, when the current period ends. Nothing is prorated.", { date: formatDate(scheduled.starts_at) })}
          </p>
        )}
        {pending && (
          <div className="flex flex-col gap-2 rounded-lg bg-warning-soft p-3 sm:flex-row sm:items-center">
            <p className="flex-1">
              {t("Your switch to {plan} is waiting for payment authorisation. It starts on {date} once authorised.", {
                plan: `${planTitle(pending.plan_name)} ${t(cycleLabel(pending.billing_cycle))}`,
                date: formatDate(sub.current_end),
              })}
            </p>
            <div className="flex gap-2">
              {pending.short_url && (
                <a href={pending.short_url} className={buttonClass("primary", "sm")}>
                  {t("Complete payment")}
                </a>
              )}
              <Button variant="ghost" size="sm" loading={cancelChange.isPending} onClick={() => cancelChange.mutate(undefined)}>
                Discard
              </Button>
            </div>
          </div>
        )}
      </CardBody>
    </Card>
  )
}

function UsageCard() {
  const usage = useQuery({ queryKey: ["subscription", "usage"], queryFn: subscriptionsApi.usage })
  const entries = Object.entries(usage.data ?? {})
  const t = useT()
  return (
    <Card>
      <CardHeader title="Usage this period" description="Monthly counters reset at the start of each month." />
      <CardBody>
        {usage.isLoading ? (
          <Skeleton className="h-32" />
        ) : usage.error ? (
          <ErrorState error={usage.error} onRetry={() => usage.refetch()} />
        ) : entries.length === 0 ? (
          <EmptyState compact title="No usage recorded yet" />
        ) : (
          <Stagger className="grid grid-cols-1 gap-5 sm:grid-cols-2">
            {entries.map(([k, v]) => {
              const pct = v.limit ? (v.used / v.limit) * 100 : 0
              return (
                <StaggerItem key={k}>
                  <div className="mb-1.5 flex items-baseline justify-between text-sm">
                    <span>{t(humanize(k))}</span>
                    <span className="tabular-nums text-muted">
                      <span className="font-medium text-fg">{formatNumber(v.used)}</span> / {v.limit === null ? t("Unlimited") : formatNumber(v.limit)}
                    </span>
                  </div>
                  <Progress value={v.limit === null ? 4 : v.limit === 0 ? 100 : pct} tone={v.limit === 0 || pct >= 90 ? "danger" : pct >= 75 ? "warning" : "primary"} />
                </StaggerItem>
              )
            })}
          </Stagger>
        )}
      </CardBody>
    </Card>
  )
}

function EntitlementsCard() {
  const ent = useQuery({ queryKey: ["subscription", "entitlements"], queryFn: subscriptionsApi.entitlements })
  const features = Object.entries(ent.data?.features ?? {})
  const limits = Object.entries(ent.data?.limits ?? {})
  const t = useT()
  return (
    <Card>
      <CardHeader title="Included in your plan" />
      <CardBody>
        {ent.isLoading ? (
          <Skeleton className="h-32" />
        ) : ent.error ? (
          <ErrorState error={ent.error} onRetry={() => ent.refetch()} />
        ) : features.length + limits.length === 0 ? (
          <EmptyState compact title="No features listed" />
        ) : (
          <div className="space-y-4">
            {limits.length > 0 && (
              <ul className="grid grid-cols-1 gap-2 text-sm sm:grid-cols-2">
                {limits.map(([k, v]) => (
                  <li key={k} className="flex items-center gap-2">
                    <span className="text-muted">{t(humanize(k))}</span>
                    <span className="ml-auto tabular-nums font-medium">{v === null ? t("Unlimited") : formatNumber(v)}</span>
                  </li>
                ))}
              </ul>
            )}
            {features.length > 0 && (
              <ul className="grid grid-cols-1 gap-2 border-t border-border pt-4 text-sm sm:grid-cols-2">
                {features.map(([k, v]) => (
                  <li key={k} className="flex items-center gap-2">
                    {v ? <Check className="size-4 text-primary" /> : <X className="size-4 text-muted" />}
                    <span className={v ? "" : "text-muted line-through"}>{t(humanize(k))}</span>
                  </li>
                ))}
              </ul>
            )}
          </div>
        )}
      </CardBody>
    </Card>
  )
}

function describeMethod(pm: PaymentMethod): { title: string; detail?: string } {
  if (pm.card) return { title: translate("{network} ending {last4}", { network: translate(humanize(pm.card.network ?? "Card")), last4: pm.card.last4 ?? "••••" }), detail: pm.card.type ? translate("{type} card", { type: translate(humanize(pm.card.type)) }) : undefined }
  if (pm.upi?.vpa) return { title: "UPI", detail: pm.upi.vpa }
  if (pm.bank) return { title: translate("Netbanking"), detail: pm.bank }
  if (pm.wallet) return { title: translate("Wallet"), detail: humanize(pm.wallet) }
  return { title: pm.method === "upi" ? "UPI" : translate(humanize(pm.method ?? "Card")) }
}

function PaymentMethodCard() {
  const pm = useQuery({ queryKey: ["subscription", "payment-method"], queryFn: subscriptionsApi.paymentMethod })
  const current = useQuery({ queryKey: ["subscription", "current"], queryFn: subscriptionsApi.current })
  const creem = current.data?.provider === "creem"
  const method = pm.data ? describeMethod(pm.data) : null
  const t = useT()
  return (
    <Card>
      <CardHeader
        title="Payment method"
        action={
          creem ? (
            <Button variant="ghost" size="sm" onClick={openCreemPortal}>
              Update
            </Button>
          ) : undefined
        }
      />
      <CardBody>
        {pm.isLoading ? (
          <Skeleton className="h-16" />
        ) : pm.error ? (
          <ErrorState error={pm.error} onRetry={() => pm.refetch()} />
        ) : method ? (
          <div className="flex items-center gap-3">
            <span className="flex h-10 w-14 items-center justify-center rounded-lg bg-gradient-to-br from-lagoon to-lagoon-2 text-white">
              <CreditCard className="size-5" />
            </span>
            <div className="text-sm">
              <p className="font-medium">{method.title}</p>
              {method.detail && <p className="text-muted">{method.detail}</p>}
            </div>
          </div>
        ) : (
          <p className="text-sm text-muted">
            {creem ? t("Your card is kept by Creem. Use Update to view or change it.") : t("No payment method on file yet. It appears here after your first payment.")}
          </p>
        )}
      </CardBody>
    </Card>
  )
}

export function YourPlanView() {
  return (
    <>
      <PageHeader title="Billing" description="Your subscription, usage and how you pay." />
      <BillingNav />
      <div className="space-y-5">
        <PlanHero />
        <div className="grid grid-cols-1 gap-5 lg:grid-cols-2">
          <UsageCard />
          <div className="space-y-5">
            <PaymentMethodCard />
            <EntitlementsCard />
          </div>
        </div>
      </div>
    </>
  )
}
