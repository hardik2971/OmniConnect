"use client"

import { PageHeader } from "@/components/shared/page-header"
import { SettingsFormCard } from "@/components/shared/settings-form"
import { workspaceApi, type WorkspaceProfile } from "@/api/settings.api"
import { timezoneOptions } from "@/lib/timezones"
import { TEAM_SIZES, WORKSPACE_CATEGORIES, WORKSPACE_CURRENCIES } from "@/constants/workspace"
import { useAuthStore } from "@/store/auth-store"

export function WorkspaceView() {
  const updateBusiness = useAuthStore((s) => s.updateBusiness)
  const zone = useAuthStore((s) => s.business?.timezone)
  return (
    <>
      <PageHeader title="Workspace" description="Your business, and the settings everyone in it shares." />
      <SettingsFormCard
        title="Business details"
        queryKey={["workspace"]}
        load={() => workspaceApi.get() as unknown as Promise<Record<string, unknown>>}
        save={async (v) => {
          const saved = await workspaceApi.update(v as Partial<WorkspaceProfile>)
          updateBusiness({ name: saved.name, timezone: saved.timezone, crm_currency: saved.crm_currency })
          return saved
        }}
        toBody={(v) => ({ ...v, team_size: v.team_size || null, business_category: v.business_category || null })}
        successMessage="Workspace saved"
        fields={[
          { name: "name", label: "Business name", required: true, full: true, max: 255 },
          { name: "business_category", label: "Industry", type: "select", options: WORKSPACE_CATEGORIES },
          { name: "team_size", label: "Team size", type: "select", options: TEAM_SIZES },
          { name: "timezone", label: "Timezone", type: "select", options: timezoneOptions(zone), hint: "Used for the calendar, schedules and reports." },
          { name: "crm_currency", label: "Deal currency", type: "select", options: WORKSPACE_CURRENCIES, hint: "Changing it doesn't convert existing deal values." },
        ]}
      />
    </>
  )
}
