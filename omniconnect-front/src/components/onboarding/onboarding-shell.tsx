"use client"

import { useEffect } from "react"
import { useRouter } from "next/navigation"
import { BrandWordmark } from "@/components/layout/brand"
import { ThemeToggle } from "@/components/layout/topbar"
import { useMounted } from "@/components/ui/dialog"
import { getToken } from "@/lib/auth-token"
import { needsOnboarding } from "@/lib/post-login"
import { homeFor } from "@/lib/rbac"
import { useAuthStore } from "@/store/auth-store"

export function OnboardingShell({ children }: { children: React.ReactNode }) {
  const router = useRouter()
  const mounted = useMounted()
  const business = useAuthStore((s) => s.business)
  const roles = useAuthStore((s) => s.roles)
  // Signed-out → sign in. Onboarding is the owner's, once: everyone else (or a finished owner) goes home.
  const leave = !!business && !needsOnboarding(business, roles)
  useEffect(() => {
    if (!getToken()) router.replace("/signin?next=/onboarding")
    else if (leave) router.replace(homeFor(roles))
  }, [router, leave, roles])
  return (
    <div className="app-canvas flex min-h-dvh flex-col">
      <header className="flex items-center justify-between px-5 py-4 sm:px-8">
        <BrandWordmark />
        <ThemeToggle />
      </header>
      <main className="flex flex-1 items-start justify-center px-4 pb-16 pt-4 sm:pt-10">{mounted && !leave ? children : null}</main>
    </div>
  )
}
