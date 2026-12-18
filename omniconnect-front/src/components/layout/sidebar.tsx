"use client"

import { useState } from "react"
import Link from "next/link"
import { usePathname } from "next/navigation"
import { AnimatePresence, motion } from "framer-motion"
import { ChevronDown, PanelLeftClose, PanelLeftOpen } from "lucide-react"
import { useQuery } from "@tanstack/react-query"
import { NAV, type NavItem } from "@/constants/nav"
import { BrandWordmark } from "@/components/layout/brand"
import { canAccess } from "@/lib/rbac"
import { useT } from "@/lib/i18n"
import { cn } from "@/lib/utils"
import { useAuthStore } from "@/store/auth-store"
import { useUiStore } from "@/store/ui-store"
import { conversationsApi } from "@/api/inbox.api"
import { notificationsApi } from "@/api/settings.api"

function isActive(pathname: string, href: string) {
  return pathname === href || pathname.startsWith(href + "/")
}

export function useVisibleNav() {
  const roles = useAuthStore((s) => s.roles)
  const supportAgent = useAuthStore((s) => !!s.user?.is_support_agent)
  return NAV.map((g) => ({
    ...g,
    items: g.items
      .filter((i) => {
        if (i.supportOnly && !supportAgent) return false
        if (i.anyOf) return i.anyOf.some((m) => canAccess(roles, m))
        return !i.module || canAccess(roles, i.module)
      })
      .map((i) => ({ ...i, children: i.children?.filter((c) => !c.module || canAccess(roles, c.module)) })),
  })).filter((g) => g.items.length)
}

function useBadges() {
  const roles = useAuthStore((s) => s.roles)
  const inbox = canAccess(roles, "inbox")
  const summary = useQuery({ queryKey: ["inbox-summary"], queryFn: conversationsApi.summary, enabled: inbox, refetchInterval: 60_000 })
  const notif = useQuery({ queryKey: ["notifications", "unread"], queryFn: notificationsApi.unreadCount, enabled: inbox, refetchInterval: 60_000 })
  return { inbox: summary.data?.unread ?? 0, notifications: notif.data?.count ?? 0 }
}

function NavLink({ item, collapsed, onNavigate }: { item: NavItem; collapsed: boolean; onNavigate?: () => void }) {
  const pathname = usePathname()
  const t = useT()
  const badges = useBadges()
  const childActive = item.children?.some((c) => isActive(pathname, c.href)) ?? false
  const active = isActive(pathname, item.href) || childActive
  const [open, setOpen] = useState(childActive)
  const expanded = open || childActive
  const Icon = item.icon
  const count = item.badge ? badges[item.badge] : 0
  const hasChildren = !!item.children?.length && !collapsed

  const body = (
    <>
      {active && (
        <motion.span
          layoutId="nav-active"
          className="absolute inset-0 rounded-[10px] bg-white/[0.08] shadow-[inset_0_0_0_1px_rgba(255,255,255,0.06)]"
          transition={{ type: "spring", stiffness: 500, damping: 40 }}
        />
      )}
      {active && <span className="absolute left-0 top-1/2 h-5 w-[3px] -translate-y-1/2 rounded-r-full bg-primary" />}
      <span className="relative flex size-5 items-center justify-center">
        <Icon className={cn("size-[18px] transition-colors", active ? "text-white" : "text-lagoon-muted group-hover:text-lagoon-fg")} />
        {collapsed && count > 0 && <span className="absolute -right-1 -top-1 size-2 rounded-full bg-accent ring-2 ring-lagoon" />}
      </span>
      {!collapsed && (
        <>
          <span className={cn("relative flex-1 truncate text-left", active ? "text-white" : "")}>{t(item.label)}</span>
          {count > 0 && (
            <span className="relative rounded-full bg-accent px-1.5 text-[11px] font-semibold tabular-nums text-white">{count > 99 ? "99+" : count}</span>
          )}
          {hasChildren && <ChevronDown className={cn("relative size-3.5 text-lagoon-muted transition-transform", expanded && "rotate-180")} />}
        </>
      )}
    </>
  )

  const cls =
    "group relative flex h-9 w-full items-center gap-3 rounded-[10px] px-2.5 text-[13.5px] font-medium text-lagoon-fg/85 transition-colors hover:text-white"

  return (
    <li>
      {hasChildren ? (
        <button className={cls} onClick={() => setOpen((o) => !o)} aria-expanded={expanded}>
          {body}
        </button>
      ) : (
        <Link href={item.href} className={cls} title={collapsed ? t(item.label) : undefined} onClick={onNavigate}>
          {body}
        </Link>
      )}
      <AnimatePresence initial={false}>
        {hasChildren && expanded && (
          <motion.ul
            initial={{ height: 0, opacity: 0 }}
            animate={{ height: "auto", opacity: 1 }}
            exit={{ height: 0, opacity: 0 }}
            transition={{ duration: 0.22, ease: [0.2, 0.7, 0.2, 1] }}
            className="ml-[21px] overflow-hidden border-l border-white/10 pl-3"
          >
            {item.children!.map((c) => {
              const on = pathname === c.href || (c.href !== item.href && pathname.startsWith(c.href + "/"))
              return (
                <li key={c.href}>
                  <Link
                    href={c.href}
                    onClick={onNavigate}
                    className={cn(
                      "my-0.5 block rounded-md px-2.5 py-1.5 text-[13px] transition-colors",
                      on ? "bg-white/[0.07] text-white" : "text-lagoon-muted hover:text-lagoon-fg",
                    )}
                  >
                    {t(c.label)}
                  </Link>
                </li>
              )
            })}
          </motion.ul>
        )}
      </AnimatePresence>
    </li>
  )
}

export function SidebarContent({ collapsed, onNavigate }: { collapsed: boolean; onNavigate?: () => void }) {
  const groups = useVisibleNav()
  const t = useT()
  const business = useAuthStore((s) => s.business)
  return (
    <div className="lagoon-pattern flex h-full flex-col text-lagoon-fg">
      <div className={cn("flex h-16 items-center px-4", collapsed && "justify-center px-0")}>
        <Link href="/" aria-label={t("OmniConnect home")} className="text-white">
          <BrandWordmark collapsed={collapsed} />
        </Link>
      </div>
      {!collapsed && business && (
        <div className="mx-3 mb-3 rounded-xl border border-white/10 bg-white/[0.04] px-3 py-2">
          <p className="text-[11px] text-lagoon-muted">{t("Workspace")}</p>
          <p className="truncate text-sm font-medium text-white">{business.name}</p>
        </div>
      )}
      <nav className="scrollbar-thin flex-1 overflow-y-auto px-3 pb-4" aria-label={t("Main")}>
        {groups.map((g) => (
          <div key={g.label} className="mt-3 first:mt-0">
            {!collapsed ? (
              <p className="px-2.5 pb-1.5 text-[11px] font-medium text-lagoon-muted/80">{t(g.label)}</p>
            ) : (
              <div className="mx-auto my-2 h-px w-6 bg-white/10" />
            )}
            <ul className="space-y-0.5">
              {g.items.map((item) => (
                <NavLink key={item.href + item.label} item={item} collapsed={collapsed} onNavigate={onNavigate} />
              ))}
            </ul>
          </div>
        ))}
      </nav>
    </div>
  )
}

export function Sidebar() {
  const collapsed = useUiStore((s) => s.collapsed)
  const toggle = useUiStore((s) => s.toggleCollapsed)
  const t = useT()
  return (
    <motion.aside
      animate={{ width: collapsed ? 76 : 264 }}
      transition={{ type: "spring", stiffness: 320, damping: 36 }}
      className="relative hidden shrink-0 lg:block"
    >
      <div className="sticky top-0 h-dvh overflow-hidden">
        <SidebarContent collapsed={collapsed} />
      </div>
      <button
        onClick={toggle}
        aria-label={t(collapsed ? "Expand sidebar" : "Collapse sidebar")}
        className="absolute -right-3 top-[22px] z-10 flex size-6 items-center justify-center rounded-full border border-border bg-surface text-muted shadow-soft transition-colors hover:text-fg"
      >
        {collapsed ? <PanelLeftOpen className="size-3.5" /> : <PanelLeftClose className="size-3.5" />}
      </button>
    </motion.aside>
  )
}
