"use client"

import { useEffect } from "react"
import { useRouter } from "next/navigation"
import { BrandWordmark } from "@/components/layout/brand"
import { ThemeToggle } from "@/components/layout/topbar"
import { useMounted } from "@/components/ui/dialog"
import { getToken } from "@/lib/auth-token"

export function OnboardingShell({ children }: { children: React.ReactNode }) {
  const router = useRouter()
  const mounted = useMounted()
  useEffect(() => {
    if (!getToken()) router.replace("/signin?next=/onboarding")
  }, [router])
  return (
    <div className="app-canvas flex min-h-dvh flex-col">
      <header className="flex items-center justify-between px-5 py-4 sm:px-8">
        <BrandWordmark />
        <ThemeToggle />
      </header>
      <main className="flex flex-1 items-start justify-center px-4 pb-16 pt-4 sm:pt-10">{mounted ? children : null}</main>
    </div>
  )
}
