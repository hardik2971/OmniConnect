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
import { subscriptionsApi } from "@/api/billing.api"
import { useMutate } from "@/hooks/use-mutate"
import { errorMessage } from "@/lib/http"
import { formatCurrency, formatDate, formatNumber, humanize } from "@/lib/utils"

function PlanHero() {
  const current = useQuery({ queryKey: ["subscription", "current"], queryFn: subscriptionsApi.current })
  const cancel = useMutate(() => subscriptionsApi.cancel(), { success: "Your plan will end at the close of this billing period", invalidate: [["subscription"]] })
  const cancelChange = useMutate(() => subscriptionsApi.cancelChange(), { success: "Scheduled plan change cancelled", invalidate: [["subscription"]] })

  const portal = async () => {
    try {
      const { url } = await subscriptionsApi.portal()
      window.open(url, "_blank", "noopener")
    } catch (e) {
      toast.error(errorMessage(e))
    }
  }

  if (current.isLoading) return <Skeleton className="h-48 rounded-[var(--radius-lg)]" />
  if (current.error) return <ErrorState error={current.error} onRetry={() => current.refetch()} />
  const sub = current.data
  if (!sub)
    return (
      <Card>
        <EmptyState
          icon={<Sparkles />}
          title="You're not on a paid plan"
          description="Choose a plan to keep sending campaigns and replying from the inbox."
          action={
            <Link href="/billing/switch-plan" className={buttonClass("primary", "md")}>
              See plans
            </Link>
          }
        />
      </Card>
    )

  const scheduled = (sub as typeof sub & { scheduled_change?: { plan_name?: string; effective_at?: string } | null }).scheduled_change
  const price = sub.billing_cycle === "yearly" ? sub.plan?.price_yearly : sub.plan?.price_monthly
  return (
    <Card className="overflow-hidden">
      <div className="lagoon-pattern relative p-6 text-white">
        <div className="flex flex-col gap-5 sm:flex-row sm:items-end sm:justify-between">
          <div>
            <div className="flex items-center gap-2">
              <StatusBadge status={sub.status} className="bg-white/15 text-white" />
              {sub.cancel_at_period_end && <Badge tone="warning">Ends {formatDate(sub.current_period_end)}</Badge>}
              {scheduled && <Badge tone="accent">Switching to {scheduled.plan_name ?? "a new plan"} on {formatDate(scheduled.effective_at)}</Badge>}
            </div>
            <motion.h2 initial={{ opacity: 0, y: 6 }} animate={{ opacity: 1, y: 0 }} className="mt-3 text-[32px] font-semibold leading-none">
              {sub.plan?.name ?? "Your plan"}
            </motion.h2>
            <p className="mt-2 text-sm text-lagoon-fg/80">
              {price !== undefined ? `${formatCurrency(price, sub.plan?.currency ?? "USD")} per ${sub.billing_cycle === "yearly" ? "year" : "month"}` : humanize(sub.billing_cycle)}
              {sub.trial_ends_at && `, trial ends ${formatDate(sub.trial_ends_at)}`}
            </p>
          </div>
          <div className="flex flex-wrap gap-2">
            <Link href="/billing/switch-plan" className={buttonClass("primary", "md")}>
              Change plan
            </Link>
            <Button variant="secondary" onClick={portal}>
              <ExternalLink /> Manage payment
            </Button>
          </div>
        </div>
      </div>
      <CardBody className="flex flex-wrap items-center gap-x-8 gap-y-3 text-sm">
        <span className="flex items-center gap-2 text-muted">
          <CalendarClock className="size-4" />
          {sub.cancel_at_period_end ? "Access until" : "Renews on"} <span className="font-medium text-fg">{formatDate(sub.current_period_end)}</span>
        </span>
        <div className="ml-auto flex gap-2">
          {scheduled ? (
            <Button variant="ghost" size="sm" loading={cancelChange.isPending} onClick={() => cancelChange.mutate(undefined)}>
              Cancel scheduled change
            </Button>
          ) : null}
          {!sub.cancel_at_period_end && (
            <Button
              variant="ghost"
              size="sm"
              className="text-danger"
              loading={cancel.isPending}
              onClick={async () => {
                if (await confirm({ title: "Cancel your subscription?", description: "You keep access until the end of the current billing period.", danger: true, confirmLabel: "Cancel plan" }))
                  cancel.mutate(undefined)
              }}
            >
              Cancel plan
            </Button>
          )}
        </div>
      </CardBody>
    </Card>
  )
}

function UsageCard() {
  const usage = useQuery({ queryKey: ["subscription", "usage"], queryFn: subscriptionsApi.usage })
  const entries = Object.entries(usage.data ?? {})
  return (
    <Card>
      <CardHeader title="Usage this period" description="Resets when your plan renews." />
      <CardBody>
        {usage.isLoading ? (
          <Skeleton className="h-32" />
        ) : usage.error ? (
          <ErrorState error={usage.error} onRetry={() => usage.refetch()} />
        ) : entries.length === 0 ? (
          <EmptyState compact title="No usage recorded yet" />
        ) : (
          <Stagger className="grid gap-5 sm:grid-cols-2">
            {entries.map(([k, v]) => {
              const pct = v.limit ? (v.used / v.limit) * 100 : 0
              return (
                <StaggerItem key={k}>
                  <div className="mb-1.5 flex items-baseline justify-between text-sm">
                    <span>{humanize(k)}</span>
                    <span className="tabular-nums text-muted">
                      <span className="font-medium text-fg">{formatNumber(v.used)}</span> / {v.limit === null ? "Unlimited" : formatNumber(v.limit)}
                    </span>
                  </div>
                  <Progress value={v.limit === null ? 4 : pct} tone={pct >= 90 ? "danger" : pct >= 75 ? "warning" : "primary"} />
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
  const entries = Object.entries(ent.data ?? {})
  return (
    <Card>
      <CardHeader title="Included in your plan" />
      <CardBody>
        {ent.isLoading ? (
          <Skeleton className="h-32" />
        ) : ent.error ? (
          <ErrorState error={ent.error} onRetry={() => ent.refetch()} />
        ) : entries.length === 0 ? (
          <EmptyState compact title="No features listed" />
        ) : (
          <ul className="grid gap-2 text-sm sm:grid-cols-2">
            {entries.map(([k, v]) => (
              <li key={k} className="flex items-center gap-2">
                {v === false ? <X className="size-4 text-muted" /> : <Check className="size-4 text-primary" />}
                <span className={v === false ? "text-muted line-through" : ""}>{humanize(k)}</span>
                {typeof v === "number" && <span className="ml-auto tabular-nums text-muted">{formatNumber(v)}</span>}
                {v === null && <span className="ml-auto text-muted">Unlimited</span>}
              </li>
            ))}
          </ul>
        )}
      </CardBody>
    </Card>
  )
}

function PaymentMethodCard() {
  const pm = useQuery({ queryKey: ["subscription", "payment-method"], queryFn: subscriptionsApi.paymentMethod })
  const portal = async () => {
    try {
      const { url } = await subscriptionsApi.portal()
      window.open(url, "_blank", "noopener")
    } catch (e) {
      toast.error(errorMessage(e))
    }
  }
  return (
    <Card>
      <CardHeader title="Payment method" action={<Button variant="ghost" size="sm" onClick={portal}>Update</Button>} />
      <CardBody>
        {pm.isLoading ? (
          <Skeleton className="h-16" />
        ) : pm.error ? (
          <ErrorState error={pm.error} onRetry={() => pm.refetch()} />
        ) : pm.data ? (
          <div className="flex items-center gap-3">
            <span className="flex h-10 w-14 items-center justify-center rounded-lg bg-gradient-to-br from-lagoon to-lagoon-2 text-white">
              <CreditCard className="size-5" />
            </span>
            <div className="text-sm">
              <p className="font-medium">
                {humanize(pm.data.brand ?? pm.data.type ?? "Card")} ending {pm.data.last4 ?? "••••"}
              </p>
              {pm.data.exp_month && (
                <p className="text-muted">
                  Expires {String(pm.data.exp_month).padStart(2, "0")}/{pm.data.exp_year}
                </p>
              )}
            </div>
          </div>
        ) : (
          <p className="text-sm text-muted">No payment method on file.</p>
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
        <div className="grid gap-5 lg:grid-cols-2">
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
