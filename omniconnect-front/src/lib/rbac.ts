/** Role-based access: which modules each membership role can open. Shared by
 *  the edge proxy (route redirects), the client guard and the sidebar. Keep it
 *  free of browser/React imports so the proxy can use it.
 *  The role keys must match the API's App\Enums\Role exactly (`satisfies Record<Role, …>` enforces it). */

import type { Role } from "@/types/models"

export type AppModule =
  | "dashboard" | "inbox" | "campaigns" | "templates" | "contacts" | "commerce"
  | "automation" | "analytics" | "connectors" | "settings" | "billing" | "user_management" | "crm"

const ALL: AppModule[] = [
  "dashboard", "inbox", "campaigns", "templates", "contacts", "commerce",
  "automation", "analytics", "connectors", "settings", "billing", "user_management", "crm",
]

export const ROLE_MODULES: Record<string, AppModule[]> = {
  owner: ALL,
  administrator: ALL,
  broadcast_manager: ["campaigns", "templates"],
  template_manager: ["templates"],
  contact_manager: ["contacts", "crm"],
  operator: ["inbox", "crm"],
  developer: ["connectors"],
  dashboard_viewer: ["dashboard", "analytics"],
  billing_manager: ["billing"],
  automation_manager: ["automation", "commerce"],
} satisfies Record<Role, AppModule[]>

export const ROLE_LABELS: Record<string, string> = {
  owner: "Owner",
  administrator: "Administrator",
  broadcast_manager: "Broadcast manager",
  template_manager: "Template manager",
  contact_manager: "Contact manager",
  operator: "Operator",
  developer: "Developer",
  dashboard_viewer: "Dashboard viewer",
  billing_manager: "Billing manager",
  automation_manager: "Automation manager",
} satisfies Record<Role, string>

/** Roles an admin can give a member (the API never assigns `owner`; ownership is transferred). */
export const ASSIGNABLE_ROLES = (Object.keys(ROLE_LABELS) as Role[]).filter((r) => r !== "owner")

export function modulesFor(roles?: readonly string[] | null): Set<AppModule> {
  const set = new Set<AppModule>()
  for (const r of roles ?? []) for (const m of ROLE_MODULES[r] ?? []) set.add(m)
  return set
}

export function canAccess(roles: readonly string[] | null | undefined, mod: AppModule | null): boolean {
  if (!mod) return true
  return modulesFor(roles).has(mod)
}

/** Longest-prefix-first route → module map. Unlisted routes are open to any signed-in user. */
const ROUTE_MODULES: [string, AppModule][] = [
  ["/campaigns/templates", "templates"],
  ["/dashboard", "dashboard"],
  ["/inbox", "inbox"],
  ["/groups", "inbox"],
  ["/notifications", "inbox"],
  ["/calling/voice-bots", "automation"],
  ["/calling/voice-campaigns", "campaigns"],
  ["/calling/numbers", "settings"],
  ["/calling", "inbox"],
  ["/campaigns", "campaigns"],
  ["/contacts/details", "crm"],
  ["/contacts/leads", "crm"],
  ["/contacts", "contacts"],
  ["/pipelines", "crm"],
  ["/calendar", "crm"],
  ["/commerce", "commerce"],
  ["/automations", "automation"],
  ["/knowledge-base", "automation"],
  ["/analytics", "analytics"],
  ["/connectors", "connectors"],
  ["/settings/team", "user_management"],
  ["/settings", "settings"],
]

/** Settings pages every member can open regardless of role (their own account). */
const OPEN_PREFIXES = ["/settings/profile", "/settings/security", "/settings/notifications"]

export function moduleForPath(pathname: string): AppModule | null {
  if (OPEN_PREFIXES.some((p) => pathname === p || pathname.startsWith(p + "/"))) return null
  for (const [prefix, mod] of ROUTE_MODULES) {
    if (pathname === prefix || pathname.startsWith(prefix + "/")) return mod
  }
  return null
}

const MODULE_HOME: Record<AppModule, string> = {
  dashboard: "/dashboard",
  inbox: "/inbox",
  campaigns: "/campaigns",
  templates: "/campaigns/templates",
  contacts: "/contacts",
  commerce: "/commerce/catalog",
  automation: "/automations",
  analytics: "/analytics/inbox",
  connectors: "/connectors/api",
  settings: "/settings",
  billing: "/billing",
  user_management: "/settings/team",
  crm: "/pipelines",
}

export function homeFor(roles?: readonly string[] | null): string {
  const mods = modulesFor(roles)
  for (const m of ALL) if (mods.has(m)) return MODULE_HOME[m]
  return "/settings/profile"
}
