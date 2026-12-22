"use client"

import { useState } from "react"
import Link from "next/link"
import { useRouter, useSearchParams } from "next/navigation"
import { useForm } from "react-hook-form"
import { zodResolver } from "@hookform/resolvers/zod"
import { z } from "zod"
import { AnimatePresence, motion } from "framer-motion"
import { Eye, EyeOff, KeyRound, Mail, MousePointerClick, Sparkles } from "lucide-react"
import { toast } from "sonner"
import { Button } from "@/components/ui/button"
import { Field, Input } from "@/components/ui/input"
import { AuthHeading } from "@/components/auth/auth-layout"
import { OtpInput } from "@/components/auth/otp-input"
import { SocialSignIn, useSocialRedirectResult } from "@/components/auth/social-sign-in"
import { authApi } from "@/api/auth.api"
import { errorMessage } from "@/lib/http"
import { routeAfterAuth } from "@/lib/post-login"
import { T, translate, useT } from "@/lib/i18n"

/** Public demo workspace (set both env vars to show the card; leave empty to hide it). */
const DEMO = {
  email: process.env.NEXT_PUBLIC_DEMO_EMAIL ?? "",
  password: process.env.NEXT_PUBLIC_DEMO_PASSWORD ?? "",
}

const schema = z.object({
  email: z.string().email("Enter a valid email address"),
  password: z.string().min(1, "Enter your password"),
})

export function SignInView() {
  const t = useT()
  const router = useRouter()
  const next = useSearchParams().get("next")
  const socialPending = useSocialRedirectResult(next)
  const [mode, setMode] = useState<"password" | "code">("password")
  const [show, setShow] = useState(false)
  const form = useForm<z.infer<typeof schema>>({ resolver: zodResolver(schema), defaultValues: { email: "", password: "" } })

  const [codeEmail, setCodeEmail] = useState("")
  const [codeSent, setCodeSent] = useState(false)
  const [code, setCode] = useState("")
  const [busy, setBusy] = useState(false)

  const onSubmit = form.handleSubmit(async (values) => {
    try {
      const res = await authApi.login(values)
      router.replace(routeAfterAuth(res, next, values.email))
    } catch (e) {
      form.setError("password", { message: errorMessage(e) })
    }
  })

  const fillDemo = () => {
    setMode("password")
    form.setValue("email", DEMO.email, { shouldValidate: true })
    form.setValue("password", DEMO.password, { shouldValidate: true })
    toast.success(translate("Demo credentials filled. Press Sign in."))
    requestAnimationFrame(() => document.querySelector<HTMLButtonElement>('form button[type="submit"]')?.focus())
  }

  const sendCode = async () => {
    if (!/\S+@\S+\.\S+/.test(codeEmail)) return toast.error(translate("Enter a valid email address"))
    setBusy(true)
    try {
      await authApi.loginOtpRequest({ email: codeEmail })
      setCodeSent(true)
      toast.success(translate("Code sent to {email}", { email: codeEmail }))
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }

  const verifyCode = async () => {
    setBusy(true)
    try {
      const res = await authApi.verifyOtpLogin({ email: codeEmail, otp: code })
      router.replace(routeAfterAuth(res, next, codeEmail))
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }

  return (
    <>
      <AuthHeading title="Welcome back" subtitle="Sign in to your OmniConnect workspace." />
      <AnimatePresence mode="wait" initial={false}>
        {mode === "password" ? (
          <motion.form key="pw" initial={{ opacity: 0, x: -10 }} animate={{ opacity: 1, x: 0 }} exit={{ opacity: 0, x: 10 }} onSubmit={onSubmit} className="space-y-4">
            <Field label="Email" htmlFor="email" error={form.formState.errors.email?.message}>
              <Input id="email" type="email" autoComplete="email" icon={<Mail />} placeholder="you@example.com" {...form.register("email")} />
            </Field>
            <Field label="Password" htmlFor="password" error={form.formState.errors.password?.message}>
              <Input
                id="password"
                type={show ? "text" : "password"}
                autoComplete="current-password"
                icon={<KeyRound />}
                {...form.register("password")}
                trailing={
                  <button type="button" onClick={() => setShow((s) => !s)} aria-label={t(show ? "Hide password" : "Show password")} className="-m-2 p-3 text-muted hover:text-fg">
                    {show ? <EyeOff className="size-4" /> : <Eye className="size-4" />}
                  </button>
                }
              />
            </Field>
            <div className="flex justify-end">
              <Link href="/forgot-password" className="text-[13px] font-medium text-primary hover:underline">
                <T>Forgot password?</T>
              </Link>
            </div>
            <Button type="submit" size="lg" className="w-full" loading={form.formState.isSubmitting}>
              Sign in
            </Button>
          </motion.form>
        ) : (
          <motion.div key="code" initial={{ opacity: 0, x: 10 }} animate={{ opacity: 1, x: 0 }} exit={{ opacity: 0, x: -10 }} className="space-y-4">
            <Field label="Email" htmlFor="code-email">
              <Input id="code-email" type="email" icon={<Mail />} value={codeEmail} onChange={(e) => setCodeEmail(e.target.value)} disabled={codeSent} placeholder="you@example.com" />
            </Field>
            {codeSent ? (
              <>
                <Field label="6-digit code" hint={<button type="button" className="text-primary hover:underline" onClick={sendCode}><T>Send a new code</T></button>}>
                  <OtpInput value={code} onChange={setCode} autoFocus />
                </Field>
                <Button size="lg" className="w-full" disabled={code.length < 6} loading={busy} onClick={verifyCode}>
                  Verify and sign in
                </Button>
              </>
            ) : (
              <Button size="lg" className="w-full" loading={busy} onClick={sendCode}>
                Email me a code
              </Button>
            )}
          </motion.div>
        )}
      </AnimatePresence>

      <div className="my-6 flex items-center gap-3 text-xs text-muted">
        <span className="h-px flex-1 bg-border" /> <T>or</T> <span className="h-px flex-1 bg-border" />
      </div>
      <Button variant="outline" size="lg" className="w-full" onClick={() => setMode(mode === "password" ? "code" : "password")}>
        {mode === "password" ? "Sign in with an email code" : "Sign in with a password"}
      </Button>
      <div className="mt-2.5">
        <SocialSignIn mode="signin" next={next} />
      </div>
      {socialPending && <p className="mt-3 text-center text-sm text-muted" role="status"><T>Finishing sign-in…</T></p>}
      <p className="mt-8 text-center text-sm text-muted">
        <T>New to OmniConnect?</T>{" "}
        <Link href="/signup" className="font-medium text-primary hover:underline">
          <T>Create a workspace</T>
        </Link>
      </p>

      {DEMO.email && DEMO.password && (
        <motion.button
          type="button"
          onClick={fillDemo}
          initial={{ opacity: 0, y: 8 }}
          animate={{ opacity: 1, y: 0 }}
          transition={{ delay: 0.15 }}
          whileHover={{ y: -2 }}
          whileTap={{ scale: 0.99 }}
          aria-label={t("Fill the sign-in form with the demo account")}
          className="group mt-6 w-full rounded-2xl border border-dashed border-primary/40 bg-primary/5 p-4 text-left transition-colors hover:border-primary hover:bg-primary/10 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-primary/20"
        >
          <span className="flex items-center justify-between gap-3">
            <span className="inline-flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide text-primary">
              <Sparkles className="size-3.5" aria-hidden /> <T>Demo access</T>
            </span>
            <span className="inline-flex items-center gap-1 text-xs font-medium text-muted transition-colors group-hover:text-primary">
              <MousePointerClick className="size-3.5" aria-hidden /> <T>Click to fill</T>
            </span>
          </span>
          <span className="mt-3 grid gap-1.5 text-sm">
            <span className="flex items-center gap-2">
              <Mail className="size-4 shrink-0 text-muted" aria-hidden />
              <span className="font-mono text-fg">{DEMO.email}</span>
            </span>
            <span className="flex items-center gap-2">
              <KeyRound className="size-4 shrink-0 text-muted" aria-hidden />
              <span className="font-mono text-fg">{DEMO.password}</span>
            </span>
          </span>
        </motion.button>
      )}
    </>
  )
}
