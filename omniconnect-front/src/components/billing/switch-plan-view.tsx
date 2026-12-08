"use client"

import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { AnimatePresence, motion } from "framer-motion"
import { Check, Sparkles } from "lucide-react"
import { toast } from "sonner"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Skeleton } from "@/components/ui/skeleton"
import { PageHeader } from "@/components/shared/page-header"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { confirm } from "@/components/shared/confirm"
import { BillingNav } from "@/components/billing/billing-nav"
import { subscriptionsApi } from "@/api/billing.api"
import { errorMessage } from "@/lib/http"
import { cn, formatCurrency } from "@/lib/utils"
import { useQueryClient } from "@tanstack/react-query"
import type { Plan } from "@/types/models"

type Cycle = "monthly" | "yearly"

function CycleToggle({ value, onChange }: { value: Cycle; onChange: (v: Cycle) => void }) {
  return (
    <div className="relative inline-flex rounded-full bg-surface-2 p-1" role="radiogroup" aria-label="Billing cycle">
      {(["monthly", "yearly"] as const).map((c) => (
        <button key={c} role="radio" aria-checked={value === c} onClick={() => onChange(c)} className="relative px-4 py-1.5 text-sm font-medium">
          {value === c && <motion.span layoutId="cycle-pill" className="absolute inset-0 rounded-full bg-surface shadow-soft" transition={{ type: "spring", stiffness: 500, damping: 36 }} />}
          <span className={cn("relative", value === c ? "text-fg" : "text-muted")}>
            {c === "monthly" ? "Monthly" : "Yearly"}
            {c === "yearly" && <span className="ml-1.5 rounded-full bg-primary-soft px-1.5 text-[11px] text-primary-strong">Save more</span>}
          </span>
        </button>
      ))}
    </div>
  )
}

function PlanCard({ plan, cycle, current, onPick, busy }: { plan: Plan; cycle: Cycle; current: boolean; onPick: () => void; busy: boolean }) {
  const price = cycle === "yearly" ? plan.price_yearly : plan.price_monthly
  const perMonth = cycle === "yearly" && price ? price / 12 : price
  return (
    <motion.div
      layout
      whileHover={{ y: -4 }}
      transition={{ type: "spring", stiffness: 380, damping: 28 }}
      className={cn(
        "relative flex h-full flex-col rounded-[var(--radius-xl)] border bg-surface p-6 shadow-soft",
        plan.is_popular ? "border-primary shadow-lift" : "border-border",
      )}
    >
      {plan.is_popular && (
        <span className="absolute -top-3 left-6 inline-flex items-center gap-1 rounded-full bg-primary px-2.5 py-0.5 text-xs font-medium text-primary-fg">
          <Sparkles className="size-3" /> Most popular
        </span>
      )}
      <h3 className="text-xl font-semibold">{plan.name}</h3>
      {plan.description && <p className="mt-1 text-sm text-muted">{plan.description}</p>}
      <div className="mt-5 flex items-baseline gap-1">
        <AnimatePresence mode="wait">
          <motion.span
            key={`${plan.id}-${cycle}`}
            initial={{ opacity: 0, y: 8 }}
            animate={{ opacity: 1, y: 0 }}
            exit={{ opacity: 0, y: -8 }}
            className="font-display text-[38px] font-semibold leading-none tabular-nums"
          >
            {perMonth === undefined ? "Custom" : formatCurrency(perMonth, plan.currency ?? "USD")}
          </motion.span>
        </AnimatePresence>
        {perMonth !== undefined && <span className="text-sm text-muted">/ month</span>}
      </div>
      <p className="mt-1 h-4 text-xs text-muted">{cycle === "yearly" && price ? `${formatCurrency(price, plan.currency ?? "USD")} billed yearly` : ""}</p>
      <ul className="my-6 flex-1 space-y-2.5 text-sm">
        {(plan.features ?? []).map((f) => (
          <li key={f} className="flex gap-2">
            <Check className="mt-0.5 size-4 shrink-0 text-primary" />
            {f}
          </li>
        ))}
      </ul>
      {current ? (
        <Badge tone="primary" className="justify-center py-2 text-sm">
          Your current plan
        </Badge>
      ) : (
        <Button variant={plan.is_popular ? "primary" : "outline"} loading={busy} onClick={onPick} className="w-full">
          Choose {plan.name}
        </Button>
      )}
    </motion.div>
  )
}

export function SwitchPlanView() {
  const qc = useQueryClient()
  const plans = useQuery({ queryKey: ["plans"], queryFn: subscriptionsApi.plans })
  const current = useQuery({ queryKey: ["subscription", "current"], queryFn: subscriptionsApi.current })
  const [cycle, setCycle] = useState<Cycle>("monthly")
  const [busy, setBusy] = useState<string | null>(null)

  const pick = async (plan: Plan) => {
    const changing = !!current.data
    if (changing && !(await confirm({ title: `Switch to ${plan.name}?`, description: "Upgrades apply now and are prorated. Downgrades take effect at your next renewal.", confirmLabel: "Switch plan" })))
      return
    setBusy(plan.id)
    try {
      const body = { plan_id: plan.id, billing_cycle: cycle }
      const res = changing ? await subscriptionsApi.change(body) : await subscriptionsApi.subscribe(body)
      if (res?.checkout_url) {
        window.location.assign(res.checkout_url)
        return
      }
      toast.success(`You're now on ${plan.name}`)
      qc.invalidateQueries({ queryKey: ["subscription"] })
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setBusy(null)
    }
  }

  return (
    <>
      <PageHeader title="Billing" description="Pick the plan that fits how your team uses WhatsApp." />
      <BillingNav />
      <div className="mb-8 flex justify-center">
        <CycleToggle value={cycle} onChange={setCycle} />
      </div>
      {plans.isLoading ? (
        <div className="grid gap-5 md:grid-cols-2 xl:grid-cols-3">
          {[0, 1, 2].map((i) => (
            <Skeleton key={i} className="h-[440px] rounded-[var(--radius-xl)]" />
          ))}
        </div>
      ) : plans.error ? (
        <ErrorState error={plans.error} onRetry={() => plans.refetch()} />
      ) : !plans.data?.length ? (
        <EmptyState title="No plans available" description="Plans will appear here once they're published." />
      ) : (
        <div className="grid gap-5 pt-3 md:grid-cols-2 xl:grid-cols-3">
          {plans.data.map((p, i) => (
            <motion.div key={p.id} initial={{ opacity: 0, y: 16 }} animate={{ opacity: 1, y: 0 }} transition={{ delay: i * 0.07 }}>
              <PlanCard
                plan={p}
                cycle={cycle}
                current={current.data?.plan?.id === p.id && current.data?.billing_cycle === cycle}
                busy={busy === p.id}
                onPick={() => pick(p)}
              />
            </motion.div>
          ))}
        </div>
      )}
    </>
  )
}
