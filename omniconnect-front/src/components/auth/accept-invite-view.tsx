"use client"

import { useState } from "react"
import { useRouter, useSearchParams } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { MailCheck } from "lucide-react"
import { toast } from "sonner"
import { Button } from "@/components/ui/button"
import { Field, Input } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { AuthHeading } from "@/components/auth/auth-layout"
import { ErrorState } from "@/components/shared/states"
import { authApi } from "@/api/auth.api"
import { errorMessage } from "@/lib/http"
import { routeAfterAuth } from "@/lib/post-login"
import { ROLE_LABELS } from "@/lib/rbac"

export function AcceptInviteView() {
  const router = useRouter()
  const token = useSearchParams().get("token") ?? ""
  const invite = useQuery({ queryKey: ["invitation", token], queryFn: () => authApi.invitation(token), enabled: !!token })
  const [name, setName] = useState("")
  const [password, setPassword] = useState("")
  const [busy, setBusy] = useState(false)

  if (!token) return <ErrorState error={new Error("This invitation link is missing its token. Open the link from your email again.")} />
  if (invite.isLoading)
    return (
      <div className="space-y-3">
        <Skeleton className="h-8 w-2/3" />
        <Skeleton className="h-4 w-1/2" />
        <Skeleton className="h-10 w-full" />
      </div>
    )
  if (invite.error) return <ErrorState error={invite.error} onRetry={() => invite.refetch()} />
  const inv = invite.data!

  const accept = async (e: React.FormEvent) => {
    e.preventDefault()
    if (!inv.user_exists) {
      if (name.trim().length < 2) return toast.error("Enter your name")
      if (password.length < 8 || !/[a-z]/i.test(password) || !/\d/.test(password))
        return toast.error("Use a password of 8+ characters with at least one letter and one number")
    }
    setBusy(true)
    try {
      const res = await authApi.acceptInvitation(inv.user_exists ? { token } : { token, name: name.trim(), password })
      router.replace(routeAfterAuth(res, null, inv.email))
    } catch (err) {
      toast.error(errorMessage(err))
    } finally {
      setBusy(false)
    }
  }

  return (
    <>
      <div className="mb-5 flex size-12 items-center justify-center rounded-2xl bg-accent-soft text-accent">
        <MailCheck className="size-6" />
      </div>
      <AuthHeading
        title={`Join ${inv.business_name}`}
        subtitle={
          <>
            {inv.inviter_name ? `${inv.inviter_name} invited you` : "You've been invited"} as{" "}
            {(inv.roles ?? []).map((r) => ROLE_LABELS[r] ?? r).join(", ") || "a member"}.
          </>
        }
      />
      <form onSubmit={accept} className="space-y-4">
        <Field label="Email">
          <Input value={inv.email} disabled />
        </Field>
        {!inv.user_exists && (
          <>
            <Field label="Your name" htmlFor="name">
              <Input id="name" value={name} onChange={(e) => setName(e.target.value)} autoComplete="name" />
            </Field>
            <Field label="Create a password" htmlFor="pw" hint="At least 8 characters, with a letter and a number.">
              <Input id="pw" type="password" value={password} onChange={(e) => setPassword(e.target.value)} autoComplete="new-password" />
            </Field>
          </>
        )}
        {inv.user_exists && (
          <p className="text-sm text-muted">You already have an OmniConnect account with this email. Accepting adds this workspace to it.</p>
        )}
        <Button type="submit" size="lg" className="w-full" loading={busy}>
          Accept invitation
        </Button>
      </form>
    </>
  )
}
