"use client"

import { useState } from "react"
import { useRouter } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { AnimatePresence, motion } from "framer-motion"
import { Check, PartyPopper, Plus, Trash2 } from "lucide-react"
import { toast } from "sonner"
import { Button } from "@/components/ui/button"
import { Card, CardBody } from "@/components/ui/card"
import { Field, Input, Select, Textarea } from "@/components/ui/input"
import { ConnectChannelCard } from "@/components/settings/channel-view"
import { usersApi, wabaApi } from "@/api/settings.api"
import { onboardingApi } from "@/api/auth.api"
import { errorMessage } from "@/lib/http"
import { ASSIGNABLE_ROLES, ROLE_LABELS } from "@/lib/rbac"
import { clearPlanIntent, planIntentHref, planIntentLabel, usePlanIntent } from "@/lib/plan-intent"
import { cn, humanize } from "@/lib/utils"
import { useAuthStore } from "@/store/auth-store"
import { T, translate, useT } from "@/lib/i18n"

const STEPS = ["Connect WhatsApp", "Business profile", "Invite your team", "All set"] as const

function Stepper({ step }: { step: number }) {
  const t = useT()
  return (
    <ol className="mb-8 flex items-center gap-2" aria-label={t("Setup progress")}>
      {STEPS.map((s, i) => {
        const done = i < step
        const active = i === step
        return (
          <li key={s} className="flex flex-1 items-center gap-2" aria-current={active ? "step" : undefined}>
            <motion.span
              animate={{ scale: active ? 1.08 : 1 }}
              className={cn(
                "flex size-8 shrink-0 items-center justify-center rounded-full text-sm font-semibold transition-colors",
                done ? "bg-primary text-primary-fg" : active ? "bg-primary-soft text-primary-strong ring-2 ring-primary" : "bg-surface-2 text-muted",
              )}
            >
              {done ? <Check className="size-4" /> : i + 1}
            </motion.span>
            <span className={cn("hidden text-[13px] md:block", active ? "font-medium text-fg" : "text-muted")}>{t(s)}</span>
            {i < STEPS.length - 1 && (
              <span className="relative h-0.5 flex-1 overflow-hidden rounded-full bg-border">
                <motion.span className="absolute inset-y-0 left-0 bg-primary" initial={false} animate={{ width: done ? "100%" : "0%" }} transition={{ duration: 0.4 }} />
              </span>
            )}
          </li>
        )
      })}
    </ol>
  )
}

function ProfileStep({ onNext }: { onNext: () => void }) {
  const t = useT()
  const business = useAuthStore((s) => s.business)
  const [about, setAbout] = useState("")
  const [vertical, setVertical] = useState("")
  const [website, setWebsite] = useState("")
  const [email, setEmail] = useState("")
  const [description, setDescription] = useState("")
  const [busy, setBusy] = useState(false)
  const save = async () => {
    setBusy(true)
    try {
      await wabaApi.update({ about: about || undefined, vertical: vertical || undefined, websites: website ? [website] : undefined, email: email || undefined, description: description || undefined })
      toast.success(translate("Business profile saved"))
      onNext()
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }
  return (
    <Card>
      <CardBody className="space-y-4">
        <div>
          <h2 className="text-xl font-semibold"><T>Tell customers who you are</T></h2>
          <p className="text-sm text-muted">{business?.name ? t("This shows on {name}'s WhatsApp profile.", { name: business.name }) : t("This shows on your WhatsApp profile.")}</p>
        </div>
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <Field label="About" hint="Up to 139 characters." className="sm:col-span-2">
            <Input value={about} maxLength={139} onChange={(e) => setAbout(e.target.value)} placeholder="Handmade leather goods, shipped worldwide" />
          </Field>
          <Field label="Industry">
            <Select value={vertical} onChange={(e) => setVertical(e.target.value)}>
              <option value="">Choose…</option>
              {["RETAIL", "APPAREL", "BEAUTY", "EDU", "FINANCE", "GROCERY", "HEALTH", "HOTEL", "PROF_SERVICES", "RESTAURANT", "TRAVEL", "OTHER"].map((v) => (
                <option key={v} value={v}>
                  {humanize(v.toLowerCase())}
                </option>
              ))}
            </Select>
          </Field>
          <Field label="Website">
            <Input type="url" value={website} onChange={(e) => setWebsite(e.target.value)} placeholder="https://" />
          </Field>
          <Field label="Contact email" className="sm:col-span-2">
            <Input type="email" value={email} onChange={(e) => setEmail(e.target.value)} />
          </Field>
          <Field label="Description" className="sm:col-span-2">
            <Textarea value={description} maxLength={512} onChange={(e) => setDescription(e.target.value)} />
          </Field>
        </div>
        <div className="flex justify-between">
          <Button variant="ghost" onClick={onNext}>
            Skip for now
          </Button>
          <Button loading={busy} onClick={save}>
            Save and continue
          </Button>
        </div>
      </CardBody>
    </Card>
  )
}

function InviteStep({ onNext }: { onNext: () => void }) {
  const t = useT()
  const [rows, setRows] = useState([{ name: "", email: "", role: "operator" }])
  const [busy, setBusy] = useState(false)
  const update = (i: number, patch: Partial<(typeof rows)[number]>) => setRows((r) => r.map((x, j) => (j === i ? { ...x, ...patch } : x)))
  const send = async () => {
    const valid = rows.filter((r) => r.name.trim() && /\S+@\S+\.\S+/.test(r.email))
    if (!valid.length) return onNext()
    setBusy(true)
    const results = await Promise.allSettled(valid.map((r) => usersApi.create({ name: r.name.trim(), email: r.email.trim(), roles: [r.role] })))
    setBusy(false)
    const failed = results.filter((r) => r.status === "rejected") as PromiseRejectedResult[]
    if (failed.length) toast.error(translate(failed.length > 1 ? "{n} invites failed: {error}" : "{n} invite failed: {error}", { n: failed.length, error: translate(errorMessage(failed[0].reason)) }))
    const ok = results.length - failed.length
    if (ok) toast.success(translate(ok > 1 ? "{n} invites sent" : "{n} invite sent", { n: ok }))
    if (!failed.length) onNext()
  }
  return (
    <Card>
      <CardBody className="space-y-4">
        <div>
          <h2 className="text-xl font-semibold"><T>Bring your team</T></h2>
          <p className="text-sm text-muted"><T>Each person gets an email invite. You can change roles any time in Settings.</T></p>
        </div>
        <ul className="space-y-2">
          <AnimatePresence initial={false}>
            {rows.map((r, i) => (
              <motion.li key={i} initial={{ opacity: 0, height: 0 }} animate={{ opacity: 1, height: "auto" }} exit={{ opacity: 0, height: 0 }} className="grid grid-cols-1 gap-2 sm:grid-cols-[1fr_1.3fr_1fr_auto]">
                <Input aria-label="Name" placeholder="Name" value={r.name} onChange={(e) => update(i, { name: e.target.value })} />
                <Input aria-label="Email" type="email" placeholder="name@example.com" value={r.email} onChange={(e) => update(i, { email: e.target.value })} />
                <Select aria-label={t("Role")} value={r.role} onChange={(e) => update(i, { role: e.target.value })}>
                  {ASSIGNABLE_ROLES.map((role) => (
                    <option key={role} value={role}>
                      {ROLE_LABELS[role]}
                    </option>
                  ))}
                </Select>
                <Button variant="ghost" size="icon" aria-label="Remove row" disabled={rows.length === 1} onClick={() => setRows((x) => x.filter((_, j) => j !== i))}>
                  <Trash2 />
                </Button>
              </motion.li>
            ))}
          </AnimatePresence>
        </ul>
        <Button variant="outline" size="sm" onClick={() => setRows((r) => [...r, { name: "", email: "", role: "operator" }])}>
          <Plus /> Add another
        </Button>
        <div className="flex justify-between">
          <Button variant="ghost" onClick={onNext}>
            Skip for now
          </Button>
          <Button loading={busy} onClick={send}>
            Send invites
          </Button>
        </div>
      </CardBody>
    </Card>
  )
}

export function OnboardingView() {
  const t = useT()
  const router = useRouter()
  const user = useAuthStore((s) => s.user)
  const updateBusiness = useAuthStore((s) => s.updateBusiness)
  const status = useQuery({ queryKey: ["channel", "status"], queryFn: wabaApi.channelStatus, retry: false })
  const [step, setStep] = useState(0)
  const next = () => setStep((s) => Math.min(s + 1, STEPS.length - 1))
  // Plan picked on the website (`/signup?plan=pro&cycle=yearly`), carried through sign-up.
  const plan = usePlanIntent()
  const [finishing, setFinishing] = useState<string | null>(null)
  // Recorded on the API so onboarding never shows again, on any device.
  const finish = async (to = "/dashboard") => {
    setFinishing(to)
    try {
      const done = await onboardingApi.complete()
      updateBusiness({ onboarding_completed: true, onboarding_completed_at: done.onboarding_completed_at })
      if (to !== "/dashboard") clearPlanIntent()
      router.replace(to)
    } catch (e) {
      toast.error(errorMessage(e))
      setFinishing(null)
    }
  }

  return (
    <div className="w-full max-w-2xl">
      <motion.h1 initial={{ opacity: 0, y: 8 }} animate={{ opacity: 1, y: 0 }} className="text-[30px] font-semibold leading-tight">
        {user?.name ? t("Welcome, {name}.", { name: user.name.split(" ")[0] }) : t("Welcome to OmniConnect.")}
      </motion.h1>
      <p className="mb-8 mt-1 text-muted"><T>Three quick steps and your team can start replying on WhatsApp.</T></p>
      <Stepper step={step} />
      <AnimatePresence mode="wait">
        <motion.div key={step} initial={{ opacity: 0, x: 24 }} animate={{ opacity: 1, x: 0 }} exit={{ opacity: 0, x: -24 }} transition={{ duration: 0.25 }}>
          {step === 0 &&
            (status.data?.connected ? (
              <Card>
                <CardBody className="flex flex-col items-center gap-3 py-10 text-center">
                  <span className="flex size-12 items-center justify-center rounded-full bg-success-soft text-success">
                    <Check className="size-6" />
                  </span>
                  <p className="font-medium">{t("Your number {number} is connected.", { number: status.data.phone_number ?? "" })}</p>
                  <Button onClick={next}>Continue</Button>
                </CardBody>
              </Card>
            ) : (
              <div className="space-y-3">
                <ConnectChannelCard onConnected={next} />
                <div className="flex justify-start">
                  <Button variant="ghost" onClick={next}>
                    I&apos;ll connect later
                  </Button>
                </div>
              </div>
            ))}
          {step === 1 && <ProfileStep onNext={next} />}
          {step === 2 && <InviteStep onNext={next} />}
          {step === 3 && (
            <Card>
              <CardBody className="flex flex-col items-center gap-4 py-12 text-center">
                <motion.span
                  initial={{ scale: 0, rotate: -30 }}
                  animate={{ scale: 1, rotate: 0 }}
                  transition={{ type: "spring", stiffness: 260, damping: 14 }}
                  className="flex size-16 items-center justify-center rounded-2xl bg-accent-soft text-accent"
                >
                  <PartyPopper className="size-8" />
                </motion.span>
                <div>
                  <h2 className="text-2xl font-semibold"><T>You&apos;re ready</T></h2>
                  <p className="mt-1 max-w-sm text-sm text-muted"><T>Head to your dashboard to send a first campaign, or open the inbox to reply to customers.</T></p>
                </div>
                {plan ? (
                  <div className="flex flex-col items-center gap-2 sm:flex-row">
                    <Button size="lg" loading={finishing === planIntentHref(plan)} disabled={!!finishing} onClick={() => void finish(planIntentHref(plan))}>
                      {t("Choose the {plan} plan", { plan: planIntentLabel(plan) })}
                    </Button>
                    <Button size="lg" variant="outline" loading={finishing === "/dashboard"} disabled={!!finishing} onClick={() => void finish()}>
                      Start with the free trial
                    </Button>
                  </div>
                ) : (
                  <Button size="lg" loading={!!finishing} onClick={() => void finish()}>
                    Go to the dashboard
                  </Button>
                )}
              </CardBody>
            </Card>
          )}
        </motion.div>
      </AnimatePresence>
    </div>
  )
}
