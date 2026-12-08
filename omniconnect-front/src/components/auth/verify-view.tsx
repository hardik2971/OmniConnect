"use client"

import { useState } from "react"
import Link from "next/link"
import { useRouter, useSearchParams } from "next/navigation"
import { ShieldCheck } from "lucide-react"
import { toast } from "sonner"
import { Button } from "@/components/ui/button"
import { AuthHeading } from "@/components/auth/auth-layout"
import { OtpInput } from "@/components/auth/otp-input"
import { authApi } from "@/api/auth.api"
import { errorMessage } from "@/lib/http"
import { routeAfterAuth } from "@/lib/post-login"
import { useAuthStore } from "@/store/auth-store"

export function VerifyView() {
  const router = useRouter()
  const params = useSearchParams()
  const method = params.get("method") === "totp" ? "totp" : "email"
  const next = params.get("next")
  const challenge = useAuthStore((s) => s.challengeToken)
  const email = useAuthStore((s) => s.pendingEmail)
  const [code, setCode] = useState("")
  const [busy, setBusy] = useState(false)

  const verify = async (e?: React.FormEvent) => {
    e?.preventDefault()
    setBusy(true)
    try {
      const res = await authApi.verify2fa({ code, challenge_token: challenge ?? undefined, email: email ?? undefined, method })
      router.replace(routeAfterAuth(res, next, email ?? undefined))
    } catch (err) {
      toast.error(errorMessage(err))
      setCode("")
    } finally {
      setBusy(false)
    }
  }

  const resend = async () => {
    try {
      await authApi.resend2faEmail({ challenge_token: challenge ?? undefined, email: email ?? undefined })
      toast.success("A new code is on its way")
    } catch (err) {
      toast.error(errorMessage(err))
    }
  }

  return (
    <>
      <div className="mb-5 flex size-12 items-center justify-center rounded-2xl bg-primary-soft text-primary">
        <ShieldCheck className="size-6" />
      </div>
      <AuthHeading
        title="Two-step verification"
        subtitle={method === "totp" ? "Enter the 6-digit code from your authenticator app." : `Enter the 6-digit code we emailed${email ? ` to ${email}` : ""}.`}
      />
      <form onSubmit={verify} className="space-y-5">
        <OtpInput value={code} onChange={setCode} autoFocus />
        <Button type="submit" size="lg" className="w-full" loading={busy} disabled={code.length < 6}>
          Verify
        </Button>
      </form>
      <div className="mt-6 flex items-center justify-between text-sm">
        {method === "email" ? (
          <button onClick={resend} className="font-medium text-primary hover:underline">
            Resend code
          </button>
        ) : (
          <span />
        )}
        <Link href="/signin" className="text-muted hover:text-fg">
          Use another account
        </Link>
      </div>
    </>
  )
}
