"use client"

import { useState } from "react"
import Link from "next/link"
import { useRouter } from "next/navigation"
import { Mail } from "lucide-react"
import { toast } from "sonner"
import { Button } from "@/components/ui/button"
import { Field, Input } from "@/components/ui/input"
import { AuthHeading } from "@/components/auth/auth-layout"
import { OtpInput } from "@/components/auth/otp-input"
import { authApi } from "@/api/auth.api"
import { errorMessage } from "@/lib/http"
import { routeAfterAuth } from "@/lib/post-login"
import { T, translate, useT } from "@/lib/i18n"

export function ForgotPasswordView() {
  const t = useT()
  const router = useRouter()
  const [step, setStep] = useState<1 | 2>(1)
  const [email, setEmail] = useState("")
  const [otp, setOtp] = useState("")
  const [password, setPassword] = useState("")
  const [confirm, setConfirm] = useState("")
  const [busy, setBusy] = useState(false)

  const request = async (e?: React.FormEvent) => {
    e?.preventDefault()
    if (!/\S+@\S+\.\S+/.test(email)) return toast.error(translate("Enter a valid email address"))
    setBusy(true)
    try {
      await authApi.requestPasswordReset({ email })
      setStep(2)
      toast.success(translate("If an account exists for this email, we've sent it a 6-digit code"))
    } catch (err) {
      toast.error(errorMessage(err))
    } finally {
      setBusy(false)
    }
  }

  const reset = async (e: React.FormEvent) => {
    e.preventDefault()
    if (password.length < 8) return toast.error(translate("Use at least 8 characters"))
    if (!/[a-z]/i.test(password) || !/\d/.test(password)) return toast.error(translate("Use at least one letter and one number"))
    if (password !== confirm) return toast.error(translate("Passwords don't match"))
    setBusy(true)
    try {
      await authApi.resetPassword({ email, otp, password, password_confirmation: confirm })
    } catch (err) {
      setBusy(false)
      return toast.error(errorMessage(err))
    }
    // The reset signs every session out; sign straight back in with the new password.
    try {
      const res = await authApi.login({ email, password })
      toast.success(translate("Password updated"))
      router.replace(routeAfterAuth(res, null, email))
    } catch {
      toast.success(translate("Password updated. Sign in with your new password."))
      router.replace("/signin")
    } finally {
      setBusy(false)
    }
  }

  return (
    <>
      <AuthHeading
        title={step === 1 ? "Reset your password" : "Choose a new password"}
        subtitle={step === 1 ? "We'll email you a code to confirm it's you." : t("Enter the code sent to {email}.", { email })}
      />
      {step === 1 ? (
        <form onSubmit={request} className="space-y-4">
          <Field label="Email" htmlFor="email">
            <Input id="email" type="email" icon={<Mail />} value={email} onChange={(e) => setEmail(e.target.value)} autoFocus />
          </Field>
          <Button type="submit" size="lg" className="w-full" loading={busy}>
            Send code
          </Button>
        </form>
      ) : (
        <form onSubmit={reset} className="space-y-4">
          <Field label="6-digit code" hint={<button type="button" onClick={() => request()} className="text-primary hover:underline"><T>Resend code</T></button>}>
            <OtpInput value={otp} onChange={setOtp} autoFocus />
          </Field>
          <Field label="New password" htmlFor="pw">
            <Input id="pw" type="password" autoComplete="new-password" value={password} onChange={(e) => setPassword(e.target.value)} />
          </Field>
          <Field label="Confirm new password" htmlFor="pw2">
            <Input id="pw2" type="password" autoComplete="new-password" value={confirm} onChange={(e) => setConfirm(e.target.value)} />
          </Field>
          <Button type="submit" size="lg" className="w-full" loading={busy} disabled={otp.length < 6}>
            Update password
          </Button>
        </form>
      )}
      <p className="mt-8 text-center text-sm text-muted">
        <Link href="/signin" className="font-medium text-primary hover:underline">
          <T>Back to sign in</T>
        </Link>
      </p>
    </>
  )
}
