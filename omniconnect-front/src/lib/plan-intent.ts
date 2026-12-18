"use client"

import { useMemo, useSyncExternalStore } from "react"
import { translate } from "@/lib/i18n"

/**
 * The plan a visitor picked on the marketing site (`/signup?plan=pro&cycle=yearly`).
 * Kept in localStorage through sign-up (incl. e-mail code and social redirects) and
 * onboarding, then handed to billing as `/billing/switch-plan?plan=pro&cycle=annual`.
 */
export type BillingCycle = "monthly" | "annual"
export interface PlanIntent {
  plan: string
  cycle: BillingCycle
}

const KEY = "oc_plan_intent"
/** The API sells these plan names (PlanCatalog::PLAN_NAMES). */
const PLANS = ["starter", "pro", "enterprise"]

/** Website uses `yearly`; billing uses `annual`. */
export function normalizeCycle(value: string | null | undefined): BillingCycle | null {
  const v = (value ?? "").toLowerCase()
  if (v === "monthly" || v === "month") return "monthly"
  if (v === "annual" || v === "yearly" || v === "year") return "annual"
  return null
}

/** Reads `plan`/`cycle` from the URL; stores them when valid. */
export function capturePlanIntent(params: URLSearchParams | { get(name: string): string | null }): PlanIntent | null {
  const plan = (params.get("plan") ?? "").toLowerCase()
  if (!PLANS.includes(plan)) return getPlanIntent()
  const intent: PlanIntent = { plan, cycle: normalizeCycle(params.get("cycle")) ?? "monthly" }
  try {
    localStorage.setItem(KEY, JSON.stringify(intent))
  } catch {
    /* storage disabled: the intent is simply not carried over */
  }
  return intent
}

export function getPlanIntent(): PlanIntent | null {
  if (typeof window === "undefined") return null
  try {
    const raw = localStorage.getItem(KEY)
    if (!raw) return null
    const v = JSON.parse(raw) as Partial<PlanIntent>
    const cycle = normalizeCycle(v.cycle)
    return v.plan && PLANS.includes(v.plan) && cycle ? { plan: v.plan, cycle } : null
  } catch {
    return null
  }
}

export function clearPlanIntent() {
  try {
    localStorage.removeItem(KEY)
  } catch {
    /* ignore */
  }
}

export function planIntentHref(intent: PlanIntent) {
  return `/billing/switch-plan?${new URLSearchParams({ plan: intent.plan, cycle: intent.cycle })}`
}

export function planIntentLabel(intent: PlanIntent) {
  const name = intent.plan.charAt(0).toUpperCase() + intent.plan.slice(1)
  return `${name} ${translate(intent.cycle === "annual" ? "Yearly" : "Monthly")}`
}

/** The plan in the URL (`plan`/`cycle`), without touching storage. */
export function parsePlanParams(params: { get(name: string): string | null }): PlanIntent | null {
  const plan = (params.get("plan") ?? "").toLowerCase()
  return PLANS.includes(plan) ? { plan, cycle: normalizeCycle(params.get("cycle")) ?? "monthly" } : null
}

const noopSubscribe = () => () => {}
const readRaw = () => {
  try {
    return localStorage.getItem(KEY)
  } catch {
    return null
  }
}

/** The stored plan intent (null during SSR and when none was chosen). */
export function usePlanIntent(): PlanIntent | null {
  const raw = useSyncExternalStore(noopSubscribe, readRaw, () => null)
  return useMemo(() => (raw ? getPlanIntent() : null), [raw])
}
