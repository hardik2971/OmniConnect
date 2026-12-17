"use client"

import { SubNav } from "@/components/shared/sub-nav"
import { canAccess } from "@/lib/rbac"
import { useAuthStore } from "@/store/auth-store"

export function CampaignsNav() {
  const roles = useAuthStore((s) => s.roles)
  const items = [
    ...(canAccess(roles, "campaigns")
      ? [
          { label: "All campaigns", href: "/campaigns" },
          { label: "Scheduled", href: "/campaigns/scheduled" },
          { label: "Meta ads", href: "/campaigns/ads" },
          { label: "Social posts", href: "/campaigns/social" },
        ]
      : []),
    ...(canAccess(roles, "templates")
      ? [
          { label: "Template library", href: "/campaigns/templates" },
          { label: "Your templates", href: "/campaigns/templates/your" },
          { label: "Email templates", href: "/campaigns/templates/email" },
        ]
      : []),
  ]
  if (!items.length) return null
  return <SubNav items={items} />
}
