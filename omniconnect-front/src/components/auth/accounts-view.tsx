"use client"

import { useState } from "react"
import Link from "next/link"
import { useRouter, useSearchParams } from "next/navigation"
import { motion } from "framer-motion"
import { ArrowRight, Building2 } from "lucide-react"
import { toast } from "sonner"
import { Avatar } from "@/components/ui/avatar"
import { AuthHeading } from "@/components/auth/auth-layout"
import { EmptyState } from "@/components/shared/states"
import { authApi } from "@/api/auth.api"
import { errorMessage } from "@/lib/http"
import { routeAfterAuth } from "@/lib/post-login"
import { ROLE_LABELS } from "@/lib/rbac"
import { useAuthStore } from "@/store/auth-store"
import { Loader2 } from "lucide-react"

export function AccountsView() {
  const router = useRouter()
  const next = useSearchParams().get("next")
  const accounts = useAuthStore((s) => s.accounts)
  const challenge = useAuthStore((s) => s.challengeToken)
  const current = useAuthStore((s) => s.business)
  const [busy, setBusy] = useState<string | null>(null)

  const list = accounts.length ? accounts : current ? [current] : []

  const pick = async (id: string) => {
    setBusy(id)
    try {
      const res = await authApi.selectAccount({ business_id: id, challenge_token: challenge ?? undefined })
      router.replace(routeAfterAuth(res, next))
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setBusy(null)
    }
  }

  return (
    <>
      <AuthHeading title="Choose a workspace" subtitle="You're a member of more than one business." />
      {list.length === 0 ? (
        <EmptyState
          icon={<Building2 />}
          title="No workspaces to show"
          description="Sign in again to see the businesses you belong to."
          action={<Link href="/signin" className="text-sm font-medium text-primary hover:underline">Back to sign in</Link>}
        />
      ) : (
        <ul className="space-y-2">
          {list.map((a, i) => (
            <motion.li key={a.id} initial={{ opacity: 0, y: 8 }} animate={{ opacity: 1, y: 0 }} transition={{ delay: i * 0.05 }}>
              <button
                onClick={() => pick(a.id)}
                disabled={!!busy}
                className="group flex w-full items-center gap-3 rounded-xl border border-border bg-surface p-3 text-left transition-all hover:-translate-y-0.5 hover:border-primary/50 hover:shadow-lift"
              >
                <Avatar name={a.name} src={a.logo_url} size={40} />
                <span className="min-w-0 flex-1">
                  <span className="block truncate font-medium">{a.name}</span>
                  <span className="block text-xs text-muted">{(a.roles ?? []).map((r) => ROLE_LABELS[r] ?? r).join(", ") || "Member"}</span>
                </span>
                {busy === a.id ? <Loader2 className="size-4 animate-spin text-primary" /> : <ArrowRight className="size-4 text-muted transition-transform group-hover:translate-x-0.5 group-hover:text-primary" />}
              </button>
            </motion.li>
          ))}
        </ul>
      )}
    </>
  )
}
