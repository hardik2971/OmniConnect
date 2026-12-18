"use client"

import { useState } from "react"
import Link from "next/link"
import { useRouter, useSearchParams } from "next/navigation"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import { motion } from "framer-motion"
import { ArrowRight, Building2, Plus } from "lucide-react"
import { toast } from "sonner"
import { Avatar } from "@/components/ui/avatar"
import { AuthHeading } from "@/components/auth/auth-layout"
import { EmptyState } from "@/components/shared/states"
import { ResourceFormDialog, type FieldDef } from "@/components/shared/resource-form"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { TEAM_SIZES, WORKSPACE_CATEGORIES } from "@/constants/workspace"
import { useMutate } from "@/hooks/use-mutate"
import { authApi } from "@/api/auth.api"
import { disconnectEcho } from "@/lib/echo"
import { errorMessage } from "@/lib/http"
import { useT } from "@/lib/i18n"
import { routeAfterAuth } from "@/lib/post-login"
import { ROLE_LABELS } from "@/lib/rbac"
import { useAuthStore } from "@/store/auth-store"
import { Loader2 } from "lucide-react"
import type { AuthPayload } from "@/types/models"

const WORKSPACE_FIELDS: FieldDef[] = [
  { name: "name", label: "Workspace name", required: true, full: true, max: 255, placeholder: "Riverside Shoes, Pune", hint: "Your team sees this name. You can change it later." },
  { name: "business_category", label: "Industry", type: "select", options: WORKSPACE_CATEGORIES },
  { name: "team_size", label: "Team size", type: "select", options: TEAM_SIZES },
]

export function AccountsView() {
  const router = useRouter()
  const next = useSearchParams().get("next")
  const qc = useQueryClient()
  const token = useAuthStore((s) => s.token)
  const stored = useAuthStore((s) => s.accounts)
  const current = useAuthStore((s) => s.business)
  const me = useQuery({ queryKey: ["me"], queryFn: authApi.me, enabled: !!token })
  const t = useT()
  const [busy, setBusy] = useState<string | null>(null)
  const [creating, setCreating] = useState(false)

  const list = token ? (me.data?.accounts ?? stored) : []

  const enter = (res: AuthPayload) => {
    // Nothing from the previous workspace may survive the switch.
    disconnectEcho()
    qc.clear()
    router.replace(routeAfterAuth(res, next))
  }

  const create = useMutate(
    (v: Record<string, unknown>) =>
      authApi.createAccount({
        name: String(v.name),
        business_category: v.business_category as string | null,
        team_size: v.team_size as string | null,
        timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
      }),
    { success: "Workspace created", onSuccess: (res) => enter(res) },
  )

  const pick = async (id: string) => {
    setBusy(id)
    try {
      enter(await authApi.selectAccount({ business_id: id }))
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setBusy(null)
    }
  }

  return (
    <>
      <AuthHeading title="Choose a workspace" subtitle={list.length > 1 ? "You're a member of more than one business." : "Workspaces you can open with this account."} />
      {list.length === 0 ? (
        <EmptyState
          icon={<Building2 />}
          title="No workspaces to show"
          description="Sign in again to see the businesses you belong to."
          action={<Link href="/signin" className="text-sm font-medium text-primary hover:underline">{t("Back to sign in")}</Link>}
        />
      ) : (
        <ul className="space-y-2">
          {list.map((a, i) => (
            <motion.li key={a.business_id} initial={{ opacity: 0, y: 8 }} animate={{ opacity: 1, y: 0 }} transition={{ delay: i * 0.05 }}>
              <button
                onClick={() => pick(a.business_id)}
                disabled={!!busy}
                className="group flex w-full items-center gap-3 rounded-xl border border-border bg-surface p-3 text-left transition-all hover:-translate-y-0.5 hover:border-primary/50 hover:shadow-lift"
              >
                <Avatar name={a.name} src={a.logo_url} size={40} />
                <span className="min-w-0 flex-1">
                  <span className="flex items-center gap-2">
                    <span className="truncate font-medium">{a.name}</span>
                    {a.business_id === current?.id && <Badge tone="primary">{t("Current")}</Badge>}
                  </span>
                  <span className="block text-xs text-muted">{(a.roles ?? []).map((r) => t(ROLE_LABELS[r] ?? r)).join(", ") || t("Member")}</span>
                </span>
                {busy === a.business_id ? <Loader2 className="size-4 animate-spin text-primary" /> : <ArrowRight className="size-4 text-muted transition-transform group-hover:translate-x-0.5 group-hover:text-primary" />}
              </button>
            </motion.li>
          ))}
        </ul>
      )}
      {list.length > 0 && (
        <Button variant="outline" className="mt-4 w-full" disabled={!!busy} onClick={() => setCreating(true)}>
          <Plus /> Create a workspace
        </Button>
      )}
      <ResourceFormDialog
        open={creating}
        onClose={() => setCreating(false)}
        title="Create a workspace"
        description="It has its own WhatsApp number, contacts, team and plan. Your free trial is shared: it doesn't start again."
        fields={WORKSPACE_FIELDS}
        submitLabel="Create workspace"
        onSubmit={(v) => create.mutateAsync(v)}
      />
    </>
  )
}
