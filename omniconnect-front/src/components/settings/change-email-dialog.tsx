"use client"

import { useState } from "react"
import { useQueryClient } from "@tanstack/react-query"
import { toast } from "sonner"
import { authApi } from "@/api/auth.api"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input } from "@/components/ui/input"
import { ApiError, errorMessage } from "@/lib/http"
import { T, useT } from "@/lib/i18n"
import { useAuthStore } from "@/store/auth-store"

type Errors = Partial<Record<"email" | "current_password" | "otp", string>>

/** Changes the person's own sign-in email: password → code sent to the new address → done. */
export function ChangeEmailDialog({ open, onClose }: { open: boolean; onClose: () => void }) {
  const t = useT()
  const qc = useQueryClient()
  const updateUser = useAuthStore((s) => s.updateUser)
  const [email, setEmail] = useState("")
  const [password, setPassword] = useState("")
  const [sentTo, setSentTo] = useState<string | null>(null)
  const [code, setCode] = useState("")
  const [errors, setErrors] = useState<Errors>({})
  const [busy, setBusy] = useState(false)

  const close = () => {
    setEmail("")
    setPassword("")
    setSentTo(null)
    setCode("")
    setErrors({})
    onClose()
  }

  const fail = (e: unknown) => {
    if (e instanceof ApiError && e.errors) setErrors(Object.fromEntries(Object.entries(e.errors).map(([k, v]) => [k, v[0]])) as Errors)
    else toast.error(errorMessage(e))
  }

  const send = async (ev?: React.FormEvent) => {
    ev?.preventDefault()
    setErrors({})
    setBusy(true)
    try {
      const res = await authApi.requestEmailChange({ email: email.trim(), current_password: password })
      setSentTo(res.email)
      setCode("")
    } catch (e) {
      fail(e)
    } finally {
      setBusy(false)
    }
  }

  const confirm = async (ev: React.FormEvent) => {
    ev.preventDefault()
    setErrors({})
    setBusy(true)
    try {
      const res = await authApi.confirmEmailChange({ otp: code.trim() })
      updateUser({ email: res.email })
      qc.invalidateQueries({ queryKey: ["users", "me"] })
      toast.success(t("Sign-in email changed"))
      close()
    } catch (e) {
      fail(e)
    } finally {
      setBusy(false)
    }
  }

  return (
    <Dialog
      open={open}
      onClose={close}
      title="Change sign-in email"
      description={sentTo ? t("We sent a 6-digit code to {email}. It works for 10 minutes.", { email: sentTo }) : "We send a code to the new address to make sure it's yours. Your current address gets a notice once it's changed."}
    >
      {!sentTo ? (
        <form onSubmit={send} className="space-y-4">
          <Field label="New email" htmlFor="new-email" error={errors.email}>
            <Input id="new-email" type="email" autoComplete="email" required value={email} onChange={(e) => setEmail(e.target.value)} />
          </Field>
          <Field
            label="Current password"
            htmlFor="email-pw"
            error={errors.current_password}
            hint="Signed up with Google, Facebook or Apple? Set a password first with Forgot password on the sign-in page."
          >
            <Input id="email-pw" type="password" autoComplete="current-password" required value={password} onChange={(e) => setPassword(e.target.value)} />
          </Field>
          <div className="flex justify-end gap-2">
            <Button type="button" variant="ghost" onClick={close}>
              Cancel
            </Button>
            <Button type="submit" loading={busy} disabled={!email.trim() || !password}>
              Send code
            </Button>
          </div>
        </form>
      ) : (
        <form onSubmit={confirm} className="space-y-4">
          <Field label="Code" htmlFor="email-code" error={errors.otp ?? errors.email}>
            <Input
              id="email-code"
              inputMode="numeric"
              autoComplete="one-time-code"
              maxLength={6}
              required
              value={code}
              onChange={(e) => setCode(e.target.value.replace(/\D/g, ""))}
              className="tabular-nums tracking-widest"
            />
          </Field>
          <p className="text-xs text-muted">
            <T>You stay signed in on your other devices. Next time, sign in with the new address.</T>
          </p>
          <div className="flex flex-wrap justify-end gap-2">
            <Button type="button" variant="ghost" disabled={busy} onClick={() => void send()}>
              Send a new code
            </Button>
            <Button type="submit" loading={busy} disabled={code.length !== 6}>
              Change email
            </Button>
          </div>
        </form>
      )}
    </Dialog>
  )
}
