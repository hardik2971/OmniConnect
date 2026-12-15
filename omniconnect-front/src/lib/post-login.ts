"use client"

import type { AuthPayload, Business } from "@/types/models"
import { useAuthStore } from "@/store/auth-store"
import { homeFor } from "@/lib/rbac"

/** True for the owner of a business whose onboarding isn't recorded as completed yet. */
export function needsOnboarding(business: Business | null | undefined, roles: readonly string[]): boolean {
  return !!business && business.onboarding_completed === false && roles.includes("owner")
}

/** Routes a login/registration response to the right next step and returns the target URL. */
export function routeAfterAuth(payload: AuthPayload, next?: string | null, email?: string): string {
  const store = useAuthStore.getState()
  if (payload.requires_2fa) {
    store.setPending({ challengeToken: payload.challenge_token ?? null, email: email ?? payload.user?.email ?? null })
    return `/auth/verify?method=${payload.two_factor_method ?? "email"}${next ? `&next=${encodeURIComponent(next)}` : ""}`
  }
  // The login already signed in to the default workspace; the picker switches to another one.
  store.setSession(payload)
  if (payload.requires_account_selection && payload.accounts?.length) {
    return `/auth/accounts${next ? `?next=${encodeURIComponent(next)}` : ""}`
  }
  const roles = useAuthStore.getState().roles
  // Only the owner runs first-run onboarding, and only until the API records it as completed.
  if (needsOnboarding(payload.business, roles)) return "/onboarding"
  return next && next.startsWith("/") && !next.startsWith("//") ? next : homeFor(roles)
}
