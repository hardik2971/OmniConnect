"use client"

import { browserTimezone, canonicalTimezone } from "@/lib/timezones"
import { useAuthStore } from "@/store/auth-store"

/** The workspace timezone; the API reads calendar dates in it. */
export function useWorkspaceZone(): string {
  const zone = useAuthStore((s) => s.business?.timezone)
  return canonicalTimezone(zone) ?? (zone ? "UTC" : browserTimezone())
}
