"use client"

import { useEffect, useMemo, useState } from "react"
import Link from "next/link"
import { useRouter, useSearchParams } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { useForm } from "react-hook-form"
import { zodResolver } from "@hookform/resolvers/zod"
import { z } from "zod"
import { AnimatePresence, motion } from "framer-motion"
import { ArrowLeft, MailCheck, Sparkles } from "lucide-react"
import { toast } from "sonner"
import { Button } from "@/components/ui/button"
import { Field, Input } from "@/components/ui/input"
import { AuthHeading } from "@/components/auth/auth-layout"
import { OtpInput } from "@/components/auth/otp-input"
import { SocialSignIn, socialEnabled } from "@/components/auth/social-sign-in"
import { authApi } from "@/api/auth.api"
import { ApiError, errorMessage } from "@/lib/http"
import { routeAfterAuth } from "@/lib/post-login"
import { capturePlanIntent, parsePlanParams, planIntentLabel } from "@/lib/plan-intent"
import { env } from "@/lib/env"
import { T, translate, useT } from "@/lib/i18n"

const schema = z.object({
  name: z.string().min(2, "Enter your full name"),
  business_name: z.string().min(2, "Enter your business name"),
  email: z.string().email("Enter a valid work email"),
  phone: z
    .string()
    .max(20, "Use at most 20 characters")
    .regex(/^[+\d\s()-]*$/, "Use digits, spaces and + only")
    .optional(),
  password: z
    .string()
    .min(8, "Use at least 8 characters")
    .regex(/[A-Z]/, "Add an uppercase letter")
    .regex(/[0-9]/, "Add a number"),
})

type Values = z.infer<typeof schema>

/** API field → form field. */
const FIELD: Record<string, keyof Values> = { phone_number: "phone", name: "name", business_name: "business_name", email: "email", password: "password" }

export function SignUpView() {
  const t = useT()
  const router = useRouter()
  const params = useSearchParams()
  // Website pricing links carry ?plan=pro&cycle=yearly: shown here, stored for onboarding → billing.
  const plan = useMemo(() => parsePlanParams(params), [params])
  useEffect(() => {
    capturePlanIntent(params)
  }, [params])

  const config = useQuery({ queryKey: ["auth-config"], queryFn: authApi.config, staleTime: 5 * 60_000, retry: 1 })
  const form = useForm<Values>({ resolver: zodResolver(schema), defaultValues: { name: "", business_name: "", email: "", phone: "", password: "" } })
  const { errors, isSubmitting } = form.formState

  const [step, setStep] = useState<"details" | "verify">("details")
  const [code, setCode] = useState("")
  const [codeError, setCodeError] = useState<string>()
  const [busy, setBusy] = useState(false)

  const body = (values: Values, otp?: string) => ({
    name: values.name.trim(),
    business_name: values.business_name.trim(),
    email: values.email.trim(),
    password: values.password,
    phone_number: values.phone?.trim() || undefined,
    otp,
  })

  const sendCode = async (email: string) => {
    await authApi.sendSignupCode({ email })
    setCode("")
    setCodeError(undefined)
    setStep("verify")
    toast.success(translate("We sent a 6-digit code to {email}", { email }))
  }

  /** Maps API errors onto the form; returns true when the server asks for the e-mail code. */
  const applyErrors = (e: unknown): boolean => {
    if (e instanceof ApiError && e.status === 409) {
      form.setError("email", { message: e.message })
      return false
    }
    if (!(e instanceof ApiError) || !e.errors) {
      toast.error(errorMessage(e))
      return false
    }
    let needsCode = false
    for (const [k, v] of Object.entries(e.errors)) {
      if (k === "otp") needsCode = true
      else if (FIELD[k]) form.setError(FIELD[k], { message: v[0] })
      else toast.error(translate(v[0]))
    }
    return needsCode
  }

  const register = async (values: Values, otp?: string) => {
    const res = await authApi.register(body(values, otp))
    router.replace(routeAfterAuth(res, "/onboarding", values.email))
  }

  const onSubmit = form.handleSubmit(async (values) => {
    try {
      if (config.data?.signup_email_otp) return await sendCode(values.email.trim())
      await register(values)
    } catch (e) {
      // The server can require the code even when the config couldn't be read: switch to the code step.
      if (applyErrors(e)) {
        try {
          await sendCode(values.email.trim())
        } catch (err) {
          applyErrors(err)
        }
      }
    }
  })

  const verify = async (e: React.FormEvent) => {
    e.preventDefault()
    setBusy(true)
    setCodeError(undefined)
    try {
      await register(form.getValues(), code)
    } catch (err) {
      if (err instanceof ApiError && err.errors?.otp) setCodeError(err.errors.otp[0])
      else if (err instanceof ApiError && err.errors) {
        applyErrors(err)
        setStep("details")
      } else toast.error(errorMessage(err))
    } finally {
      setBusy(false)
    }
  }

  const resend = async () => {
    setBusy(true)
    try {
      await sendCode(form.getValues("email").trim())
    } catch (err) {
      toast.error(errorMessage(err))
    } finally {
      setBusy(false)
    }
  }

  return (
    <>
      <AuthHeading title="Create your workspace" subtitle="Start a 14-day trial. No card needed." />
      {plan && (
        <p className="-mt-2 mb-5 flex items-center gap-2 rounded-xl bg-primary-soft px-3 py-2 text-[13px] text-primary-strong">
          <Sparkles className="size-4 shrink-0" aria-hidden />
          {t("Your trial includes everything. The {plan} plan will be ready when you subscribe.", { plan: planIntentLabel(plan) })}
        </p>
      )}
      <AnimatePresence mode="wait" initial={false}>
        {step === "details" ? (
          <motion.form key="details" initial={{ opacity: 0, x: -10 }} animate={{ opacity: 1, x: 0 }} exit={{ opacity: 0, x: 10 }} onSubmit={onSubmit} className="space-y-4">
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <Field label="Your name" htmlFor="name" error={errors.name?.message}>
                <Input id="name" autoComplete="name" {...form.register("name")} />
              </Field>
              <Field label="Business name" htmlFor="business_name" error={errors.business_name?.message}>
                <Input id="business_name" autoComplete="organization" {...form.register("business_name")} />
              </Field>
            </div>
            <Field label="Work email" htmlFor="email" error={errors.email?.message}>
              <Input id="email" type="email" autoComplete="email" {...form.register("email")} />
            </Field>
            <Field label="Phone (optional)" htmlFor="phone" error={errors.phone?.message}>
              <Input id="phone" type="tel" autoComplete="tel" placeholder="+1 555 010 2030" {...form.register("phone")} />
            </Field>
            <Field label="Password" htmlFor="password" error={errors.password?.message} hint="8+ characters with an uppercase letter and a number.">
              <Input id="password" type="password" autoComplete="new-password" {...form.register("password")} />
            </Field>
            <Button type="submit" size="lg" className="w-full" loading={isSubmitting} disabled={config.isLoading}>
              {config.data?.signup_email_otp ? "Continue" : "Create workspace"}
            </Button>
          </motion.form>
        ) : (
          <motion.form key="verify" initial={{ opacity: 0, x: 10 }} animate={{ opacity: 1, x: 0 }} exit={{ opacity: 0, x: -10 }} onSubmit={verify} className="space-y-4">
            <div className="flex items-start gap-3 rounded-xl border border-border bg-surface p-3">
              <MailCheck className="mt-0.5 size-5 shrink-0 text-primary" aria-hidden />
              <p className="text-sm text-muted">
                {t("Enter the 6-digit code we sent to {email} to confirm it's your address.").split("{email}")[0]}
                <span className="font-medium text-fg">{form.getValues("email")}</span>
                {t("Enter the 6-digit code we sent to {email} to confirm it's your address.").split("{email}")[1]}
              </p>
            </div>
            <Field
              label="Verification code"
              error={codeError}
              hint={
                <button type="button" onClick={resend} disabled={busy} className="text-primary hover:underline disabled:opacity-50">
                  <T>Send a new code</T>
                </button>
              }
            >
              <OtpInput value={code} onChange={setCode} autoFocus />
            </Field>
            <Button type="submit" size="lg" className="w-full" loading={busy} disabled={code.length < 6}>
              Verify and create workspace
            </Button>
            <Button variant="ghost" className="w-full" onClick={() => setStep("details")}>
              <ArrowLeft /> Change details
            </Button>
          </motion.form>
        )}
      </AnimatePresence>
      {step === "details" && socialEnabled() && (
        <>
          <div className="my-6 flex items-center gap-3 text-xs text-muted">
            <span className="h-px flex-1 bg-border" /> <T>or</T> <span className="h-px flex-1 bg-border" />
          </div>
          <SocialSignIn mode="signup" next="/onboarding" businessName={() => form.getValues("business_name")} />
        </>
      )}
      <p className="mt-6 text-center text-xs text-muted">
        {t("By continuing you agree to the {terms} and {privacy}.").split(/\{terms\}|\{privacy\}/)[0]}
        <a href={`${env.websiteUrl}/legal/terms`} className="underline" target="_blank" rel="noreferrer">
          <T>Terms</T>
        </a>
        {t("By continuing you agree to the {terms} and {privacy}.").split(/\{terms\}|\{privacy\}/)[1]}
        <a href={`${env.websiteUrl}/legal/privacy`} className="underline" target="_blank" rel="noreferrer">
          <T>Privacy Policy</T>
        </a>
        {t("By continuing you agree to the {terms} and {privacy}.").split(/\{terms\}|\{privacy\}/)[2]}
      </p>
      <p className="mt-8 text-center text-sm text-muted">
        <T>Already have an account?</T>{" "}
        <Link href="/signin" className="font-medium text-primary hover:underline">
          <T>Sign in</T>
        </Link>
      </p>
    </>
  )
}
