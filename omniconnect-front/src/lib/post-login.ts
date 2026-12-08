"use client"

import type { AuthPayload } from "@/types/models"
import { useAuthStore } from "@/store/auth-store"
import { homeFor } from "@/lib/rbac"

/** Routes a login/registration response to the right next step and returns the target URL. */
export function routeAfterAuth(payload: AuthPayload, next?: string | null, email?: string): string {
  const store = useAuthStore.getState()
  if (payload.requires_2fa) {
    store.setPending({ challengeToken: payload.challenge_token ?? null, email: email ?? payload.user?.email ?? null })
    return `/auth/verify?method=${payload.two_factor_method ?? "email"}${next ? `&next=${encodeURIComponent(next)}` : ""}`
  }
  if (payload.requires_account_selection && payload.accounts?.length) {
    store.setPending({ accounts: payload.accounts, challengeToken: payload.challenge_token ?? payload.token ?? null, email: email ?? null })
    return `/auth/accounts${next ? `?next=${encodeURIComponent(next)}` : ""}`
  }
  store.setSession(payload)
  if (payload.business && payload.business.onboarding_completed === false) return "/onboarding"
  const roles = useAuthStore.getState().roles
  return next && next.startsWith("/") && !next.startsWith("//") ? next : homeFor(roles)
}
