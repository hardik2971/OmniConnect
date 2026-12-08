"use client"

import { useState } from "react"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import { AnimatePresence, motion } from "framer-motion"
import { KeyRound, Mail, ShieldCheck, ShieldOff, Smartphone } from "lucide-react"
import { toast } from "sonner"
/* eslint-disable @next/next/no-img-element */
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { PageHeader } from "@/components/shared/page-header"
import { ErrorState } from "@/components/shared/states"
import { CopyButton } from "@/components/shared/copy-button"
import { OtpInput } from "@/components/auth/otp-input"
import { twoFactorApi } from "@/api/auth.api"
import { errorMessage } from "@/lib/http"
import { cn } from "@/lib/utils"

type Method = "email" | "totp"

function EnableDialog({ open, onClose, onDone }: { open: boolean; onClose: () => void; onDone: () => void }) {
  const [method, setMethod] = useState<Method | null>(null)
  const [totp, setTotp] = useState<{ secret: string; otpauth_url: string; qr_code?: string } | null>(null)
  const [code, setCode] = useState("")
  const [busy, setBusy] = useState(false)
  const [recovery, setRecovery] = useState<string[] | null>(null)

  const reset = () => {
    setMethod(null)
    setTotp(null)
    setCode("")
    setRecovery(null)
  }
  const close = () => {
    reset()
    onClose()
  }

  const start = async (m: Method) => {
    setBusy(true)
    try {
      if (m === "email") await twoFactorApi.sendEmailOtp()
      else setTotp(await twoFactorApi.setupTotp())
      setMethod(m)
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }

  const verify = async () => {
    setBusy(true)
    try {
      if (method === "email") {
        await twoFactorApi.verifyEmailOtp({ code })
        toast.success("Two-step verification is on")
        onDone()
        close()
      } else {
        const res = await twoFactorApi.verifyTotp({ code })
        toast.success("Two-step verification is on")
        onDone()
        if (res?.recovery_codes?.length) setRecovery(res.recovery_codes)
        else close()
      }
    } catch (e) {
      toast.error(errorMessage(e))
      setCode("")
    } finally {
      setBusy(false)
    }
  }

  const qrSrc = totp?.qr_code
    ? totp.qr_code.startsWith("data:") || totp.qr_code.startsWith("http")
      ? totp.qr_code
      : `data:image/svg+xml;utf8,${encodeURIComponent(totp.qr_code)}`
    : null

  return (
    <Dialog
      open={open}
      onClose={close}
      title={recovery ? "Save your recovery codes" : "Turn on two-step verification"}
      description={recovery ? "Each code signs you in once if you lose your device. Store them somewhere safe." : undefined}
      footer={
        recovery ? (
          <Button onClick={close}>I&apos;ve saved them</Button>
        ) : method ? (
          <>
            <Button variant="ghost" onClick={reset}>
              Back
            </Button>
            <Button onClick={verify} loading={busy} disabled={code.length < 6}>
              Verify and turn on
            </Button>
          </>
        ) : undefined
      }
    >
      <AnimatePresence mode="wait" initial={false}>
        {recovery ? (
          <motion.div key="rec" initial={{ opacity: 0 }} animate={{ opacity: 1 }} className="space-y-3">
            <div className="grid grid-cols-2 gap-2 rounded-xl bg-surface-2 p-4 font-mono text-sm">
              {recovery.map((c) => (
                <span key={c}>{c}</span>
              ))}
            </div>
            <CopyButton value={recovery.join("\n")} label="Copy codes" />
          </motion.div>
        ) : !method ? (
          <motion.div key="pick" initial={{ opacity: 0, x: -8 }} animate={{ opacity: 1, x: 0 }} exit={{ opacity: 0, x: 8 }} className="grid gap-3">
            {(
              [
                { m: "totp" as const, icon: <Smartphone />, title: "Authenticator app", body: "Google Authenticator, 1Password, Authy or similar. Works offline." },
                { m: "email" as const, icon: <Mail />, title: "Email code", body: "We email a 6-digit code each time you sign in." },
              ]
            ).map((o) => (
              <button
                key={o.m}
                disabled={busy}
                onClick={() => start(o.m)}
                className="flex items-start gap-3 rounded-xl border border-border p-4 text-left transition-all hover:border-primary/50 hover:bg-primary-soft/30"
              >
                <span className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-primary-soft text-primary-strong [&_svg]:size-[18px]">{o.icon}</span>
                <span>
                  <span className="block font-medium">{o.title}</span>
                  <span className="text-sm text-muted">{o.body}</span>
                </span>
              </button>
            ))}
          </motion.div>
        ) : (
          <motion.div key="verify" initial={{ opacity: 0, x: 8 }} animate={{ opacity: 1, x: 0 }} className="space-y-4">
            {method === "totp" && totp && (
              <div className="flex flex-col items-center gap-3 sm:flex-row sm:items-start">
                {qrSrc ? (
                  <img src={qrSrc} alt="QR code for your authenticator app" className="size-40 rounded-xl border border-border bg-white p-2" />
                ) : (
                  <div className="flex size-40 items-center justify-center rounded-xl border border-dashed border-border p-3 text-center text-xs text-muted">
                    Add the key manually in your app
                  </div>
                )}
                <div className="min-w-0 flex-1 space-y-2 text-sm">
                  <p className="text-muted">Scan the code with your authenticator app, or enter this key:</p>
                  <code className="block break-all rounded-lg bg-surface-2 px-3 py-2 font-mono text-[13px]">{totp.secret}</code>
                  <CopyButton value={totp.secret} label="Copy key" />
                </div>
              </div>
            )}
            {method === "email" && <p className="text-sm text-muted">We sent a 6-digit code to your email address.</p>}
            <Field label="Enter the 6-digit code">
              <OtpInput value={code} onChange={setCode} autoFocus />
            </Field>
          </motion.div>
        )}
      </AnimatePresence>
    </Dialog>
  )
}

function DisableDialog({ open, onClose, onDone }: { open: boolean; onClose: () => void; onDone: () => void }) {
  const [password, setPassword] = useState("")
  const [code, setCode] = useState("")
  const [busy, setBusy] = useState(false)
  const submit = async () => {
    setBusy(true)
    try {
      await twoFactorApi.disable({ password: password || undefined, code: code || undefined })
      toast.success("Two-step verification is off")
      onDone()
      onClose()
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }
  return (
    <Dialog
      open={open}
      onClose={onClose}
      title="Turn off two-step verification?"
      description="Your account will be protected by your password only."
      size="sm"
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button variant="danger" loading={busy} onClick={submit} disabled={!password && code.length < 6}>
            Turn off
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        <Field label="Password" htmlFor="dis-pw">
          <Input id="dis-pw" type="password" icon={<KeyRound />} value={password} onChange={(e) => setPassword(e.target.value)} />
        </Field>
        <Field label="Or a current verification code">
          <OtpInput value={code} onChange={setCode} />
        </Field>
      </div>
    </Dialog>
  )
}

export function SecurityView() {
  const qc = useQueryClient()
  const status = useQuery({ queryKey: ["2fa-status"], queryFn: twoFactorApi.status })
  const [enable, setEnable] = useState(false)
  const [disable, setDisable] = useState(false)
  const refresh = () => qc.invalidateQueries({ queryKey: ["2fa-status"] })
  const on = !!status.data?.enabled

  return (
    <>
      <PageHeader title="Security" description="Protect your sign-in with a second step." />
      <Card>
        <CardHeader
          title="Two-step verification"
          description="After your password, you'll confirm it's you with a code."
          action={status.data && <Badge tone={on ? "success" : "neutral"} dot>{on ? "On" : "Off"}</Badge>}
        />
        <CardBody>
          {status.isLoading ? (
            <Skeleton className="h-20" />
          ) : status.error ? (
            <ErrorState error={status.error} onRetry={() => status.refetch()} />
          ) : (
            <div className="flex flex-col gap-4 rounded-xl bg-surface-2/60 p-4 sm:flex-row sm:items-center">
              <motion.span
                key={String(on)}
                initial={{ scale: 0.6, rotate: -20 }}
                animate={{ scale: 1, rotate: 0 }}
                className={cn("flex size-11 shrink-0 items-center justify-center rounded-xl", on ? "bg-success-soft text-success" : "bg-warning-soft text-warning")}
              >
                {on ? <ShieldCheck className="size-5" /> : <ShieldOff className="size-5" />}
              </motion.span>
              <div className="flex-1 text-sm">
                {on ? (
                  <p>
                    Codes come from your {status.data?.method === "totp" ? "authenticator app" : "email"}. Keep that method available when you sign in.
                  </p>
                ) : (
                  <p>Anyone with your password can sign in. Add a second step to block them.</p>
                )}
              </div>
              {on ? (
                <Button variant="outline" onClick={() => setDisable(true)}>
                  Turn off
                </Button>
              ) : (
                <Button onClick={() => setEnable(true)}>Turn on</Button>
              )}
            </div>
          )}
        </CardBody>
      </Card>
      <EnableDialog open={enable} onClose={() => setEnable(false)} onDone={refresh} />
      <DisableDialog open={disable} onClose={() => setDisable(false)} onDone={refresh} />
    </>
  )
}
