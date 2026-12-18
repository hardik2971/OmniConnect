"use client"

import Link from "next/link"
import { usePathname } from "next/navigation"
import { motion } from "framer-motion"
import { useT } from "@/lib/i18n"
import { canAccess } from "@/lib/rbac"
import { cn } from "@/lib/utils"
import { useAuthStore } from "@/store/auth-store"
import { SETTINGS_SECTIONS } from "@/components/settings/settings-sections"

export function useSettingsSections() {
  const roles = useAuthStore((s) => s.roles)
  return SETTINGS_SECTIONS.filter((s) => !s.module || !roles.length || canAccess(roles, s.module))
}

export function SettingsNav() {
  const pathname = usePathname()
  const t = useT()
  const sections = useSettingsSections()
  const groups = Array.from(new Set(sections.map((s) => s.group)))
  return (
    <>
      {/* Mobile: horizontal scroller */}
      <nav aria-label={t("Settings")} className="scrollbar-thin -mx-4 mb-5 flex gap-1.5 overflow-x-auto px-4 pb-1 lg:hidden">
        <Link
          href="/settings"
          className={cn("shrink-0 rounded-full border px-3 py-1.5 text-[13px]", pathname === "/settings" ? "border-primary bg-primary-soft text-primary-strong" : "border-border text-muted")}
        >
          {t("Overview")}
        </Link>
        {sections.map((s) => (
          <Link
            key={s.href}
            href={s.href}
            className={cn(
              "shrink-0 rounded-full border px-3 py-1.5 text-[13px]",
              pathname === s.href || pathname.startsWith(s.href + "/") ?"border-primary bg-primary-soft text-primary-strong" : "border-border text-muted",
            )}
          >
            {t(s.label)}
          </Link>
        ))}
      </nav>
      {/* Desktop: grouped rail */}
      <nav aria-label={t("Settings")} className="sticky top-24 hidden w-56 shrink-0 self-start lg:block">
        <Link href="/settings" className="mb-4 block font-display text-lg font-semibold">
          {t("Settings")}
        </Link>
        {groups.map((g) => (
          <div key={g} className="mb-4">
            <p className="mb-1 px-2.5 text-[11px] font-medium text-muted">{t(g)}</p>
            <ul className="space-y-0.5">
              {sections
                .filter((s) => s.group === g)
                .map((s) => {
                  const active = pathname === s.href || pathname.startsWith(s.href + "/")
                  const Icon = s.icon
                  return (
                    <li key={s.href}>
                      <Link
                        href={s.href}
                        className={cn(
                          "relative flex items-center gap-2.5 rounded-lg px-2.5 py-1.5 text-[13.5px] transition-colors",
                          active ? "text-fg" : "text-muted hover:text-fg",
                        )}
                      >
                        {active && (
                          <motion.span
                            layoutId="settings-active"
                            className="absolute inset-0 rounded-lg bg-surface shadow-soft"
                            transition={{ type: "spring", stiffness: 500, damping: 40 }}
                          />
                        )}
                        <Icon className={cn("relative size-4", active && "text-primary")} />
                        <span className="relative">{t(s.label)}</span>
                      </Link>
                    </li>
                  )
                })}
            </ul>
          </div>
        ))}
      </nav>
    </>
  )
}
