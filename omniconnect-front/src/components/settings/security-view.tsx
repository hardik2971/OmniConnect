"use client"

import { useState } from "react"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import { AnimatePresence, motion } from "framer-motion"
import { Download, LifeBuoy, Mail, RefreshCw, ShieldCheck, ShieldOff, Smartphone } from "lucide-react"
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
import { SessionsCard } from "@/components/settings/sessions-card"
import { twoFactorApi } from "@/api/auth.api"
import { errorMessage } from "@/lib/http"
import { cn, downloadBlob } from "@/lib/utils"
import { canAccess } from "@/lib/rbac"
import { useRoles } from "@/store/auth-store"
import { T, useT } from "@/lib/i18n"

type Method = "email" | "totp"

/** Freshly issued recovery codes: shown once, with copy and download. */
function RecoveryCodesList({ codes }: { codes: string[] }) {
  const t = useT()
  const text = codes.join("\n")
  return (
    <div className="space-y-3">
      <div className="grid grid-cols-2 gap-2 rounded-xl bg-surface-2 p-4 font-mono text-sm">
        {codes.map((c) => (
          <span key={c}>{c}</span>
        ))}
      </div>
      <p className="text-xs text-muted">{t("You won't see these codes again. Each one works once, in place of a verification code.")}</p>
      <div className="flex flex-wrap gap-2">
        <CopyButton value={text} label="Copy codes" />
        <Button
          variant="outline"
          size="sm"
          onClick={() => downloadBlob(new Blob([`OmniConnect recovery codes\n\n${text}\n`], { type: "text/plain" }), "omniconnect-recovery-codes.txt")}
        >
          <Download /> Download
        </Button>
      </div>
    </div>
  )
}

function EnableDialog({ open, onClose, onDone }: { open: boolean; onClose: () => void; onDone: () => void }) {
  const t = useT()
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
      const res = method === "email" ? await twoFactorApi.verifyEmailOtp({ code }) : await twoFactorApi.verifyTotp({ code })
      toast.success(t("Two-step verification is on"))
      onDone()
      if (res?.recovery_codes?.length) setRecovery(res.recovery_codes)
      else close()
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
      description={recovery ? "If you lose access to your codes, each of these signs you in once. Store them somewhere safe." : undefined}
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
          <motion.div key="rec" initial={{ opacity: 0 }} animate={{ opacity: 1 }}>
            <RecoveryCodesList codes={recovery} />
          </motion.div>
        ) : !method ? (
          <motion.div key="pick" initial={{ opacity: 0, x: -8 }} animate={{ opacity: 1, x: 0 }} exit={{ opacity: 0, x: 8 }} className="grid gap-3">
            {(
              [
                { m: "totp" as const, icon: <Smartphone />, title: t("Authenticator app"), body: t("Google Authenticator, 1Password, Authy or similar. Works offline.") },
                { m: "email" as const, icon: <Mail />, title: t("Email code"), body: t("We email a 6-digit code each time you sign in.") },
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
                {qrSrc && <img src={qrSrc} alt={t("QR code for your authenticator app")} className="size-40 rounded-xl border border-border bg-white p-2" />}
                <div className="min-w-0 flex-1 space-y-2 text-sm">
                  <p className="text-muted">{t("In your authenticator app, add an account with this setup key (time based):")}</p>
                  <code className="block break-all rounded-lg bg-surface-2 px-3 py-2 font-mono text-[13px]">{totp.secret}</code>
                  <div className="flex flex-wrap items-center gap-2">
                    <CopyButton value={totp.secret} label="Copy key" />
                    <a href={totp.otpauth_url} className="text-[13px] font-medium text-primary hover:underline">
                      <T>Open in authenticator app</T>
                    </a>
                  </div>
                </div>
              </div>
            )}
            {method === "email" && <p className="text-sm text-muted">{t("We sent a 6-digit code to your email address.")}</p>}
            <Field label="Enter the 6-digit code">
              <OtpInput value={code} onChange={setCode} autoFocus />
            </Field>
          </motion.div>
        )}
      </AnimatePresence>
    </Dialog>
  )
}

/**
 * Asks for proof before a sensitive 2FA change: a current 6-digit code (emailed on request for the
 * email method, or from the authenticator app) or one of the recovery codes.
 */
function CodeConfirmDialog({
  open,
  onClose,
  method,
  title,
  description,
  confirmLabel,
  danger,
  onConfirm,
}: {
  open: boolean
  onClose: () => void
  method: Method
  title: string
  description: string
  confirmLabel: string
  danger?: boolean
  onConfirm: (code: string) => Promise<void>
}) {
  const t = useT()
  const [code, setCode] = useState("")
  const [recovery, setRecovery] = useState("")
  const [useRecovery, setUseRecovery] = useState(false)
  const [sent, setSent] = useState(false)
  const [sending, setSending] = useState(false)
  const [busy, setBusy] = useState(false)

  const close = () => {
    setCode("")
    setRecovery("")
    setUseRecovery(false)
    setSent(false)
    onClose()
  }
  const send = async () => {
    setSending(true)
    try {
      await twoFactorApi.sendEmailOtp()
      setSent(true)
      toast.success(t("We emailed you a code"))
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setSending(false)
    }
  }
  const value = useRecovery ? recovery.trim() : code
  const ready = useRecovery ? value.replace(/[^a-z0-9]/gi, "").length === 10 : code.length === 6
  const submit = async () => {
    setBusy(true)
    try {
      await onConfirm(value)
      close()
    } catch (e) {
      toast.error(errorMessage(e))
      setCode("")
    } finally {
      setBusy(false)
    }
  }

  return (
    <Dialog
      open={open}
      onClose={close}
      title={title}
      description={description}
      size="sm"
      footer={
        <>
          <Button variant="ghost" onClick={close}>
            Cancel
          </Button>
          <Button variant={danger ? "danger" : "primary"} loading={busy} onClick={submit} disabled={!ready}>
            {confirmLabel}
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        {useRecovery ? (
          <Field label="Recovery code" htmlFor="rc">
            <Input id="rc" autoFocus autoComplete="off" placeholder="xxxxx-xxxxx" value={recovery} onChange={(e) => setRecovery(e.target.value)} />
          </Field>
        ) : (
          <>
            {method === "email" && (
              <div className="flex items-center justify-between gap-3 rounded-xl bg-surface-2/60 p-3 text-sm">
                <span className="text-muted">{sent ? t("Enter the code we emailed you.") : t("We'll email a 6-digit code to confirm.")}</span>
                <Button size="sm" variant="outline" loading={sending} onClick={send}>
                  <Mail /> {sent ? "Resend" : "Email me a code"}
                </Button>
              </div>
            )}
            <Field label={method === "totp" ? "Code from your authenticator app" : "6-digit code"}>
              <OtpInput value={code} onChange={setCode} autoFocus={method === "totp"} />
            </Field>
          </>
        )}
        <button type="button" onClick={() => setUseRecovery(!useRecovery)} className="text-sm font-medium text-primary hover:underline">
          {useRecovery ? t("Use a verification code instead") : t("Use a recovery code instead")}
        </button>
      </div>
    </Dialog>
  )
}

export function SecurityView() {
  const t = useT()
  const qc = useQueryClient()
  const status = useQuery({ queryKey: ["2fa-status"], queryFn: twoFactorApi.status })
  const isAdmin = canAccess(useRoles(), "settings") // the workspace setting is changed by administrators only
  const [enable, setEnable] = useState(false)
  const [disable, setDisable] = useState(false)
  const [regenerate, setRegenerate] = useState(false)
  const [newCodes, setNewCodes] = useState<string[] | null>(null)
  const refresh = () => qc.invalidateQueries({ queryKey: ["2fa-status"] })
  const on = !!status.data?.enabled
  const method: Method = status.data?.method === "totp" ? "totp" : "email"
  const remaining = status.data?.recovery_codes_remaining ?? 0

  return (
    <>
      <PageHeader title="Security" description="Protect your sign-in, and see where it's being used." />
      <div className="space-y-5">
        <Card>
          <CardHeader
            title="Two-step verification"
            description="After your password, everyone in this workspace confirms it's them with a code."
            action={
              status.data && (
                <Badge tone={on ? "success" : "neutral"} dot>
                  {on ? t("On") : t("Off")}
                </Badge>
              )
            }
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
                    <p>{method === "totp" ? t("Codes come from your authenticator app. Keep that method available when you sign in.") : t("Codes come from your email. Keep that method available when you sign in.")}</p>
                  ) : (
                    <p>{t("Anyone with your password can sign in. Add a second step to block them.")}</p>
                  )}
                </div>
                {!isAdmin ? (
                  <p className="text-xs text-muted">{t("Only administrators can change this.")}</p>
                ) : on ? (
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

        {on && isAdmin && (
          <Card>
            <CardHeader
              title="Recovery codes"
              description="Use one of these instead of a verification code if you can't get a code. Each works once."
              action={
                <Badge tone={remaining > 2 ? "success" : "warning"}>
                  {t("{n} left", { n: remaining })}
                </Badge>
              }
            />
            <CardBody className="flex flex-col gap-3 sm:flex-row sm:items-center">
              <span className="flex size-11 shrink-0 items-center justify-center rounded-xl bg-primary-soft text-primary-strong">
                <LifeBuoy className="size-5" />
              </span>
              <p className="flex-1 text-sm text-muted">
                {remaining === 0 ? t("You have no recovery codes left. Generate a new set now.") : t("Generating a new set replaces your old codes.")}
              </p>
              <Button variant="outline" onClick={() => setRegenerate(true)}>
                <RefreshCw /> Generate new codes
              </Button>
            </CardBody>
          </Card>
        )}
        <SessionsCard />
      </div>

      <EnableDialog open={enable} onClose={() => setEnable(false)} onDone={refresh} />
      <CodeConfirmDialog
        open={disable}
        onClose={() => setDisable(false)}
        method={method}
        danger
        title="Turn off two-step verification?"
        description="Sign-in will be protected by passwords only. Confirm with a code."
        confirmLabel="Turn off"
        onConfirm={async (code) => {
          await twoFactorApi.disable({ code })
          toast.success(t("Two-step verification is off"))
          refresh()
        }}
      />
      <CodeConfirmDialog
        open={regenerate}
        onClose={() => setRegenerate(false)}
        method={method}
        title="Generate new recovery codes?"
        description="Your current recovery codes stop working. Confirm with a code."
        confirmLabel="Generate"
        onConfirm={async (code) => {
          const res = await twoFactorApi.regenerateRecoveryCodes({ code })
          setNewCodes(res.recovery_codes)
          refresh()
        }}
      />
      <Dialog
        open={!!newCodes}
        onClose={() => setNewCodes(null)}
        title="Save your new recovery codes"
        description="Your old codes no longer work."
        footer={<Button onClick={() => setNewCodes(null)}>I&apos;ve saved them</Button>}
      >
        {newCodes && <RecoveryCodesList codes={newCodes} />}
      </Dialog>
    </>
  )
}
