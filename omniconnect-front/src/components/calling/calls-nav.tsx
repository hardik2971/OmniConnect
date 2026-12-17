"use client"

import { SubNav } from "@/components/shared/sub-nav"
import { canAccess, type AppModule } from "@/lib/rbac"
import { useAuthStore } from "@/store/auth-store"

const PAGES: { label: string; href: string; module: AppModule }[] = [
  { label: "WhatsApp calls", href: "/calling", module: "inbox" },
  { label: "Phone calls", href: "/calling/phone", module: "inbox" },
  { label: "Live calls", href: "/calling/live", module: "inbox" },
  { label: "Voice bots", href: "/calling/voice-bots", module: "automation" },
  { label: "Voice campaigns", href: "/calling/voice-campaigns", module: "campaigns" },
  { label: "Phone numbers", href: "/calling/numbers", module: "settings" },
]

export function CallsNav() {
  const roles = useAuthStore((s) => s.roles)
  const items = PAGES.filter((p) => canAccess(roles, p.module))
  return items.length > 1 ? <SubNav items={items} className="mb-6" /> : null
}
