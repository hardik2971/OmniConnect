"use client"

import { useEffect } from "react"
import { usePathname, useRouter } from "next/navigation"
import { motion } from "framer-motion"
import { useQuery } from "@tanstack/react-query"
import { ShieldOff } from "lucide-react"
import { Sidebar, SidebarContent } from "@/components/layout/sidebar"
import { Topbar } from "@/components/layout/topbar"
import { CommandPalette } from "@/components/layout/command-palette"
import { AssistantPanel } from "@/components/assistant/assistant-panel"
import { Sheet, useMounted } from "@/components/ui/dialog"
import { BrandMark } from "@/components/layout/brand"
import { EmptyState } from "@/components/shared/states"
import { buttonClass } from "@/components/ui/button"
import { authApi } from "@/api/auth.api"
import { getToken } from "@/lib/auth-token"
import { useT } from "@/lib/i18n"
import { canAccess, homeFor, moduleForPath } from "@/lib/rbac"
import { RealtimeBridge } from "@/providers/realtime"
import { CallProvider } from "@/components/calling/call-provider"
import { CallOverlay } from "@/components/calling/call-overlay"
import { useAuthStore } from "@/store/auth-store"
import { useUiStore } from "@/store/ui-store"
import Link from "next/link"

/** Client guard: the proxy already redirects signed-out users; this covers
 *  client navigations and refreshes the membership (roles) from /auth/me. */
function useSessionGuard() {
  const router = useRouter()
  const pathname = usePathname()
  const token = useAuthStore((s) => s.token)
  const setProfile = useAuthStore((s) => s.setProfile)

  useEffect(() => {
    if (!getToken()) router.replace(`/signin?next=${encodeURIComponent(pathname)}`)
  }, [token, pathname, router])

  const me = useQuery({ queryKey: ["me"], queryFn: authApi.me, enabled: !!token, staleTime: 5 * 60_000 })
  useEffect(() => {
    if (me.data) setProfile({ user: me.data.user, business: me.data.business, roles: me.data.roles ?? [], accounts: me.data.accounts })
  }, [me.data, setProfile])
}

export function AppShell({ children }: { children: React.ReactNode }) {
  const mounted = useMounted()
  if (!mounted) return <ShellSplash />
  return (
    <CallProvider>
      <AppShellInner>{children}</AppShellInner>
    </CallProvider>
  )
}

/** Shown for the first paint while the persisted session hydrates from storage. */
function ShellSplash() {
  return (
    <div className="app-canvas flex min-h-dvh items-center justify-center">
      <motion.div animate={{ scale: [1, 1.06, 1] }} transition={{ duration: 1.4, repeat: Infinity }}>
        <BrandMark size={44} />
      </motion.div>
    </div>
  )
}

function AppShellInner({ children }: { children: React.ReactNode }) {
  useSessionGuard()
  const pathname = usePathname()
  const t = useT()
  const roles = useAuthStore((s) => s.roles)
  const mobileNav = useUiStore((s) => s.mobileNav)
  const setMobileNav = useUiStore((s) => s.setMobileNav)
  const mod = moduleForPath(pathname)
  const allowed = !roles.length || canAccess(roles, mod)
  const fullBleed = pathname.startsWith("/inbox") || pathname.startsWith("/automations/chatbots/builder") || pathname.startsWith("/groups")

  return (
    <div className="app-canvas flex min-h-dvh">
      <a href="#main" className="sr-only focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-[80] focus:rounded-lg focus:bg-surface focus:px-3 focus:py-2">
        {t("Skip to content")}
      </a>
      <Sidebar />
      <Sheet open={mobileNav} onClose={() => setMobileNav(false)} side="left" className="w-[280px] border-0 p-0">
        <SidebarContent collapsed={false} onNavigate={() => setMobileNav(false)} />
      </Sheet>
      <div className="flex min-w-0 flex-1 flex-col">
        <Topbar />
        <main id="main" className={fullBleed ? "flex min-h-0 flex-1 flex-col" : "mx-auto w-full max-w-[1400px] flex-1 px-4 py-6 sm:px-6 lg:px-8 lg:py-8"}>
          <motion.div
            key={pathname}
            initial={{ opacity: 0, y: 8 }}
            animate={{ opacity: 1, y: 0 }}
            transition={{ duration: 0.28, ease: [0.2, 0.7, 0.2, 1] }}
            className={fullBleed ? "flex min-h-0 flex-1 flex-col" : undefined}
          >
            {allowed ? (
              children
            ) : (
              <EmptyState
                icon={<ShieldOff />}
                title="Your role can't open this page"
                description="Ask a workspace owner or administrator to grant you access."
                action={
                  <Link href={homeFor(roles)} className={buttonClass("outline", "sm")}>
                    {t("Go to your home page")}
                  </Link>
                }
              />
            )}
          </motion.div>
        </main>
      </div>
      <CommandPalette />
      <AssistantPanel />
      <RealtimeBridge />
      <CallOverlay />
    </div>
  )
}
