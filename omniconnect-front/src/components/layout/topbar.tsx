"use client"

import Link from "next/link"
import { useRouter } from "next/navigation"
import { useTheme } from "next-themes"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import { motion } from "framer-motion"
import { Bell, Building2, LogOut, Menu as MenuIcon, Moon, Search, Settings, Sparkles, Sun, User } from "lucide-react"
import { Avatar } from "@/components/ui/avatar"
import { Button } from "@/components/ui/button"
import { Menu } from "@/components/ui/menu"
import { useMounted } from "@/components/ui/dialog"
import { authApi } from "@/api/auth.api"
import { notificationsApi } from "@/api/settings.api"
import { LanguageMenu } from "@/components/layout/language-menu"
import { useAiEnabled } from "@/hooks/use-ai-enabled"
import { disconnectEcho } from "@/lib/echo"
import { useT } from "@/lib/i18n"
import { canAccess, ROLE_LABELS } from "@/lib/rbac"
import { cn, timeAgo } from "@/lib/utils"
import { useAuthStore } from "@/store/auth-store"
import { useUiStore } from "@/store/ui-store"

export function ThemeToggle() {
  const { resolvedTheme, setTheme } = useTheme()
  const mounted = useMounted()
  const dark = mounted && resolvedTheme === "dark"
  return (
    <Button variant="ghost" size="icon" aria-label={dark ? "Switch to light mode" : "Switch to dark mode"} onClick={() => setTheme(dark ? "light" : "dark")}>
      <motion.span key={dark ? "d" : "l"} initial={{ rotate: -90, opacity: 0 }} animate={{ rotate: 0, opacity: 1 }} className="flex">
        {dark ? <Sun /> : <Moon />}
      </motion.span>
    </Button>
  )
}

function NotificationBell() {
  const router = useRouter()
  const t = useT()
  const roles = useAuthStore((s) => s.roles)
  const enabled = canAccess(roles, "inbox")
  const count = useQuery({ queryKey: ["notifications", "unread"], queryFn: notificationsApi.unreadCount, enabled, refetchInterval: 60_000 })
  const latest = useQuery({ queryKey: ["notifications", "latest"], queryFn: () => notificationsApi.list({ per_page: 5 }), enabled })
  if (!enabled) return null
  const n = count.data?.count ?? 0
  return (
    <Menu
      className="w-80"
      trigger={(p) => (
        <Button variant="ghost" size="icon" aria-label={n ? t("Notifications, {n} unread", { n }) : "Notifications"} {...p}>
          <span className="relative flex">
            <Bell />
            {n > 0 && (
              <span className="absolute -right-1 -top-1 flex size-2.5">
                <span className="absolute inline-flex size-full animate-pulse-ring rounded-full bg-accent" />
                <span className="relative inline-flex size-2.5 rounded-full bg-accent ring-2 ring-surface" />
              </span>
            )}
          </span>
        </Button>
      )}
    >
      <div className="flex items-center justify-between px-2.5 py-2">
        <p className="text-sm font-semibold">{t("Notifications")}</p>
        <Link href="/notifications" className="text-xs text-primary hover:underline">
          {t("View all")}
        </Link>
      </div>
      <div className="max-h-80 overflow-y-auto">
        {(latest.data?.items ?? []).length === 0 && <p className="px-2.5 py-6 text-center text-sm text-muted">{t("You're all caught up.")}</p>}
        {latest.data?.items.map((item) => (
          <button
            key={item.id}
            role="menuitem"
            onClick={() => router.push(item.link || "/notifications")}
            className="flex w-full gap-2.5 rounded-lg px-2.5 py-2 text-left hover:bg-surface-2"
          >
            <span className={cn("mt-1.5 size-2 shrink-0 rounded-full", item.read_at ? "bg-transparent" : "bg-accent")} />
            <span className="min-w-0 flex-1">
              <span className="block truncate text-sm font-medium">{item.title}</span>
              {item.body && <span className="block truncate text-xs text-muted">{item.body}</span>}
              <span className="text-[11px] text-muted">{timeAgo(item.created_at)}</span>
            </span>
          </button>
        ))}
      </div>
    </Menu>
  )
}

function UserMenu() {
  const user = useAuthStore((s) => s.user)
  const roles = useAuthStore((s) => s.roles)
  const t = useT()
  const logout = useAuthStore((s) => s.logout)
  const router = useRouter()
  const qc = useQueryClient()
  const signOut = async () => {
    try {
      await authApi.logout()
    } catch {
      /* token may already be invalid — sign out locally regardless */
    }
    disconnectEcho()
    logout()
    qc.clear()
    router.replace("/signin")
  }
  return (
    <Menu
      trigger={(p) => (
        <button {...p} className="flex items-center gap-2 rounded-full p-0.5 pr-2 transition-colors hover:bg-surface-2" aria-label={t("Account menu")}>
          <Avatar name={user?.name} src={user?.avatar_url ?? user?.profile_picture} size={32} />
          <span className="hidden text-left md:block">
            <span className="block max-w-[140px] truncate text-[13px] font-medium leading-tight">{user?.name ?? t("Account")}</span>
            <span className="block text-[11px] leading-tight text-muted">{t(ROLE_LABELS[roles[0] ?? ""] ?? "Member")}</span>
          </span>
        </button>
      )}
      items={[
        { label: "Your profile", icon: <User />, onSelect: () => router.push("/settings/profile") },
        { label: "Settings", icon: <Settings />, onSelect: () => router.push("/settings") },
        { label: "Switch or add workspace", icon: <Building2 />, onSelect: () => router.push("/auth/accounts") },
        { label: "Sign out", icon: <LogOut />, danger: true, onSelect: signOut },
      ]}
    />
  )
}

export function Topbar() {
  const setPalette = useUiStore((s) => s.setPalette)
  const setMobileNav = useUiStore((s) => s.setMobileNav)
  const openAssistant = useUiStore((s) => s.openAssistant)
  const aiEnabled = useAiEnabled()
  const t = useT()
  return (
    <header className="glass sticky top-0 z-30 flex h-16 items-center gap-3 border-b border-border/70 px-4 sm:px-6">
      <Button variant="ghost" size="icon" className="lg:hidden" aria-label="Open navigation" onClick={() => setMobileNav(true)}>
        <MenuIcon />
      </Button>
      <button
        onClick={() => setPalette(true)}
        aria-label={t("Search pages and actions")}
        className="flex h-10 w-full min-w-0 max-w-md items-center gap-2.5 rounded-xl border border-border bg-surface/70 px-3 text-sm text-muted transition-colors hover:border-primary/40 hover:text-fg"
      >
        <Search className="size-4" />
        <span className="min-w-0 flex-1 truncate text-left">
          <span className="sm:hidden">{t("Search")}</span>
          <span className="hidden sm:inline">{t("Search pages and actions")}</span>
        </span>
        <kbd className="hidden rounded border border-border bg-surface-2 px-1.5 text-[11px] sm:inline">Ctrl K</kbd>
      </button>
      <div className="ml-auto flex items-center gap-1">
        {aiEnabled && (
          <Button variant="ghost" aria-label="Assistant" onClick={() => openAssistant()} className="px-2.5 text-primary hover:text-primary-strong">
            <Sparkles />
            <span className="hidden xl:inline">{t("Assistant")}</span>
          </Button>
        )}
        <LanguageMenu className="hidden sm:block" />
        <ThemeToggle />
        <NotificationBell />
        <UserMenu />
      </div>
    </header>
  )
}
