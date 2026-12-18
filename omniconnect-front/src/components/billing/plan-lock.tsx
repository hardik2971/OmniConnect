"use client"

import Link from "next/link"
import { useQuery } from "@tanstack/react-query"
import { Lock } from "lucide-react"
import { buttonClass } from "@/components/ui/button"
import { subscriptionsApi } from "@/api/billing.api"
import { PLANS_PATH } from "@/lib/plan-gate"
import { T } from "@/lib/i18n"
import { cn } from "@/lib/utils"

/** The workspace's entitlements (shared cache with the billing pages). */
export function useEntitlements() {
  return useQuery({ queryKey: ["subscription", "entitlements"], queryFn: subscriptionsApi.entitlements, staleTime: 60_000 })
}

/**
 * Is a plan feature on for this workspace? `undefined` while loading (treat as allowed: the API
 * still refuses what the plan doesn't include).
 */
export function usePlanFeature(feature: string): boolean | undefined {
  const ent = useEntitlements()
  if (!ent.data) return undefined
  return ent.data.features?.[feature] ?? true
}

/**
 * A notice shown when the plan doesn't include `feature`: names the cheapest plan that does and
 * links to the plans page. Renders nothing when the feature is included (or still loading).
 */
export function PlanLock({ feature, title, description, className }: { feature: string; title: string; description?: string; className?: string }) {
  const allowed = usePlanFeature(feature)
  const tiers = useQuery({ queryKey: ["subscription", "tiers"], queryFn: subscriptionsApi.tiers, enabled: allowed === false, staleTime: 300_000 })
  if (allowed !== false) return null
  const tier = tiers.data?.tiers.find((t) => t.features[feature])
  return (
    <div className={cn("mb-6 flex flex-col gap-3 rounded-[var(--radius-lg)] border border-border bg-surface-2 p-4 text-sm sm:flex-row sm:items-center", className)}>
      <span className="grid size-9 shrink-0 place-items-center rounded-full bg-primary-soft text-primary">
        <Lock className="size-4" />
      </span>
      <div className="flex-1">
        <p className="font-medium">
          <T>{title}</T>
        </p>
        <p className="text-muted">
          {description ? <T>{description}</T> : null}
          {tier ? (
            <>
              {description ? " " : ""}
              <T>Included from the</T> {tier.name} <T>plan.</T>
            </>
          ) : null}
        </p>
      </div>
      <Link href={PLANS_PATH} className={buttonClass("primary", "sm")}>
        <T>See plans</T>
      </Link>
    </div>
  )
}
