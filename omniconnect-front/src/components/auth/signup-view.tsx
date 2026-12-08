"use client"

import Link from "next/link"
import { useRouter } from "next/navigation"
import { useForm } from "react-hook-form"
import { zodResolver } from "@hookform/resolvers/zod"
import { z } from "zod"
import { Button } from "@/components/ui/button"
import { Field, Input } from "@/components/ui/input"
import { AuthHeading } from "@/components/auth/auth-layout"
import { authApi } from "@/api/auth.api"
import { ApiError, errorMessage } from "@/lib/http"
import { routeAfterAuth } from "@/lib/post-login"
import { env } from "@/lib/env"
import { toast } from "sonner"

const schema = z
  .object({
    name: z.string().min(2, "Enter your full name"),
    business_name: z.string().min(2, "Enter your business name"),
    email: z.string().email("Enter a valid work email"),
    phone: z.string().optional(),
    password: z
      .string()
      .min(8, "Use at least 8 characters")
      .regex(/[A-Z]/, "Add an uppercase letter")
      .regex(/[0-9]/, "Add a number"),
  })

type Values = z.infer<typeof schema>

export function SignUpView() {
  const router = useRouter()
  const form = useForm<Values>({ resolver: zodResolver(schema), defaultValues: { name: "", business_name: "", email: "", phone: "", password: "" } })
  const { errors, isSubmitting } = form.formState

  const onSubmit = form.handleSubmit(async (values) => {
    try {
      const res = await authApi.register(values)
      router.replace(routeAfterAuth(res, "/onboarding", values.email))
    } catch (e) {
      if (e instanceof ApiError && e.errors) {
        for (const [k, v] of Object.entries(e.errors)) form.setError(k as keyof Values, { message: v[0] })
      } else toast.error(errorMessage(e))
    }
  })

  return (
    <>
      <AuthHeading title="Create your workspace" subtitle="Start a 14-day trial. No card needed." />
      <form onSubmit={onSubmit} className="space-y-4">
        <div className="grid gap-4 sm:grid-cols-2">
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
        <Button type="submit" size="lg" className="w-full" loading={isSubmitting}>
          Create workspace
        </Button>
        <p className="text-center text-xs text-muted">
          By continuing you agree to the{" "}
          <a href={`${env.websiteUrl}/terms`} className="underline" target="_blank" rel="noreferrer">
            Terms
          </a>{" "}
          and{" "}
          <a href={`${env.websiteUrl}/privacy`} className="underline" target="_blank" rel="noreferrer">
            Privacy Policy
          </a>
          .
        </p>
      </form>
      <p className="mt-8 text-center text-sm text-muted">
        Already have an account?{" "}
        <Link href="/signin" className="font-medium text-primary hover:underline">
          Sign in
        </Link>
      </p>
    </>
  )
}
