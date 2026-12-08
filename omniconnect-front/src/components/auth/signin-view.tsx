"use client"

import { useState } from "react"
import Link from "next/link"
import { useRouter, useSearchParams } from "next/navigation"
import { useForm } from "react-hook-form"
import { zodResolver } from "@hookform/resolvers/zod"
import { z } from "zod"
import { AnimatePresence, motion } from "framer-motion"
import { Eye, EyeOff, KeyRound, Mail } from "lucide-react"
import { toast } from "sonner"
import { Button } from "@/components/ui/button"
import { Field, Input } from "@/components/ui/input"
import { AuthHeading } from "@/components/auth/auth-layout"
import { OtpInput } from "@/components/auth/otp-input"
import { authApi } from "@/api/auth.api"
import { errorMessage } from "@/lib/http"
import { routeAfterAuth } from "@/lib/post-login"

const schema = z.object({
  email: z.string().email("Enter a valid email address"),
  password: z.string().min(1, "Enter your password"),
})

export function SignInView() {
  const router = useRouter()
  const next = useSearchParams().get("next")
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

  const sendCode = async () => {
    if (!/\S+@\S+\.\S+/.test(codeEmail)) return toast.error("Enter a valid email address")
    setBusy(true)
    try {
      await authApi.loginOtpRequest({ email: codeEmail })
      setCodeSent(true)
      toast.success(`Code sent to ${codeEmail}`)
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
              <Input id="email" type="email" autoComplete="email" icon={<Mail />} placeholder="you@company.com" {...form.register("email")} />
            </Field>
            <Field label="Password" htmlFor="password" error={form.formState.errors.password?.message}>
              <Input
                id="password"
                type={show ? "text" : "password"}
                autoComplete="current-password"
                icon={<KeyRound />}
                {...form.register("password")}
                trailing={
                  <button type="button" onClick={() => setShow((s) => !s)} aria-label={show ? "Hide password" : "Show password"} className="-m-2 p-3 text-muted hover:text-fg">
                    {show ? <EyeOff className="size-4" /> : <Eye className="size-4" />}
                  </button>
                }
              />
            </Field>
            <div className="flex justify-end">
              <Link href="/forgot-password" className="text-[13px] font-medium text-primary hover:underline">
                Forgot password?
              </Link>
            </div>
            <Button type="submit" size="lg" className="w-full" loading={form.formState.isSubmitting}>
              Sign in
            </Button>
          </motion.form>
        ) : (
          <motion.div key="code" initial={{ opacity: 0, x: 10 }} animate={{ opacity: 1, x: 0 }} exit={{ opacity: 0, x: -10 }} className="space-y-4">
            <Field label="Email" htmlFor="code-email">
              <Input id="code-email" type="email" icon={<Mail />} value={codeEmail} onChange={(e) => setCodeEmail(e.target.value)} disabled={codeSent} placeholder="you@company.com" />
            </Field>
            {codeSent ? (
              <>
                <Field label="6-digit code" hint={<button type="button" className="text-primary hover:underline" onClick={sendCode}>Send a new code</button>}>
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
        <span className="h-px flex-1 bg-border" /> or <span className="h-px flex-1 bg-border" />
      </div>
      <Button variant="outline" size="lg" className="w-full" onClick={() => setMode(mode === "password" ? "code" : "password")}>
        {mode === "password" ? "Sign in with an email code" : "Sign in with a password"}
      </Button>
      <p className="mt-8 text-center text-sm text-muted">
        New to OmniConnect?{" "}
        <Link href="/signup" className="font-medium text-primary hover:underline">
          Create a workspace
        </Link>
      </p>
    </>
  )
}
