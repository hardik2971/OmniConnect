import { ApiError } from "@/lib/http"

/** Where every "upgrade" prompt leads. */
export const PLANS_PATH = "/billing/switch-plan"

/** The data of a plan-gate refusal (402 SUBSCRIPTION_REQUIRED, 403 PLAN_UPGRADE_REQUIRED / PLAN_LIMIT_REACHED). */
export interface PlanGateError {
  code: "SUBSCRIPTION_REQUIRED" | "PLAN_UPGRADE_REQUIRED" | "PLAN_LIMIT_REACHED"
  feature?: string
  limit?: number | null
  used?: number | null
  current_plan?: string | null
  /** The cheapest plan that allows it; null when none does. */
  required_plan?: string | null
}

const CODES = ["SUBSCRIPTION_REQUIRED", "PLAN_UPGRADE_REQUIRED", "PLAN_LIMIT_REACHED"]

/** The plan gate behind an error, or null for any other error. */
export function planGateError(err: unknown): PlanGateError | null {
  if (!(err instanceof ApiError) || (err.status !== 402 && err.status !== 403)) return null
  const data = err.data as { code?: unknown } | null | undefined
  return data && typeof data === "object" && typeof data.code === "string" && CODES.includes(data.code) ? (data as PlanGateError) : null
}
