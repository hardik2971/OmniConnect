"use client"

import { useState } from "react"
import Link from "next/link"
import { useRouter, useSearchParams } from "next/navigation"
import { ShieldCheck } from "lucide-react"
import { toast } from "sonner"
import { Button } from "@/components/ui/button"
import { AuthHeading } from "@/components/auth/auth-layout"
import { OtpInput } from "@/components/auth/otp-input"
import { Input } from "@/components/ui/input"
import { authApi } from "@/api/auth.api"
import { errorMessage } from "@/lib/http"
import { routeAfterAuth } from "@/lib/post-login"
import { useAuthStore } from "@/store/auth-store"
import { T, translate, useT } from "@/lib/i18n"

export function VerifyView() {
  const t = useT()
  const router = useRouter()
  const params = useSearchParams()
  const method = params.get("method") === "totp" ? "totp" : "email"
  const next = params.get("next")
  const challenge = useAuthStore((s) => s.challengeToken)
  const email = useAuthStore((s) => s.pendingEmail)
  const [code, setCode] = useState("")
  const [busy, setBusy] = useState(false)
  // Recovery-code sign-in (single-use codes issued when 2FA was turned on).
  const [useRecovery, setUseRecovery] = useState(false)
  const [recovery, setRecovery] = useState("")

  const verify = async (e?: React.FormEvent) => {
    e?.preventDefault()
    setBusy(true)
    try {
      const secret = useRecovery ? { recovery_code: recovery.trim() } : { code }
      const res = await authApi.verify2fa({ ...secret, challenge_token: challenge ?? undefined, email: email ?? undefined, method })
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
      toast.success(translate("A new code is on its way"))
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
        subtitle={
          useRecovery
            ? "Enter one of the recovery codes you saved when two-step verification was turned on."
            : method === "totp"
              ? "Enter the 6-digit code from your authenticator app."
              : email ? t("Enter the 6-digit code we emailed to {email}.", { email }) : "Enter the 6-digit code we emailed."
        }
      />
      <form onSubmit={verify} className="space-y-5">
        {useRecovery ? (
          <Input aria-label="Recovery code" autoFocus autoComplete="off" placeholder="xxxxx-xxxxx" value={recovery} onChange={(e) => setRecovery(e.target.value)} />
        ) : (
          <OtpInput value={code} onChange={setCode} autoFocus />
        )}
        <Button
          type="submit"
          size="lg"
          className="w-full"
          loading={busy}
          disabled={useRecovery ? recovery.replace(/[^a-z0-9]/gi, "").length !== 10 : code.length < 6}
        >
          Verify
        </Button>
        <button type="button" onClick={() => setUseRecovery(!useRecovery)} className="w-full text-center text-sm font-medium text-primary hover:underline">
          {t(useRecovery ? "Use a verification code instead" : "Use a recovery code")}
        </button>
      </form>
      <div className="mt-6 flex items-center justify-between text-sm">
        {method === "email" ? (
          <button onClick={resend} className="font-medium text-primary hover:underline">
            <T>Resend code</T>
          </button>
        ) : (
          <span />
        )}
        <Link href="/signin" className="text-muted hover:text-fg">
          <T>Use another account</T>
        </Link>
      </div>
    </>
  )
}
