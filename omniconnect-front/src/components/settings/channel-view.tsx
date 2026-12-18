"use client"

import { useRef, useState } from "react"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import { motion } from "framer-motion"
import { AlertTriangle, Camera, CheckCircle2, Link2Off, RefreshCw, Smartphone, Trash2, Zap } from "lucide-react"
import { toast } from "sonner"
import { Avatar } from "@/components/ui/avatar"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Field, Input } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { PageHeader } from "@/components/shared/page-header"
import { ErrorState } from "@/components/shared/states"
import { SettingsFormCard } from "@/components/shared/settings-form"
import { confirm } from "@/components/shared/confirm"
import { wabaApi } from "@/api/settings.api"
import { useMutate } from "@/hooks/use-mutate"
import { errorMessage } from "@/lib/http"
import { T, useT } from "@/lib/i18n"
import { humanize } from "@/lib/utils"
import { embeddedSignupEnabled, runEmbeddedSignup } from "@/components/settings/meta-signup"

const VERTICALS = [
  "OTHER", "AUTO", "BEAUTY", "APPAREL", "EDU", "ENTERTAIN", "EVENT_PLAN", "FINANCE", "GROCERY", "GOVT", "HOTEL",
  "HEALTH", "NONPROFIT", "PROF_SERVICES", "RETAIL", "TRAVEL", "RESTAURANT",
]

export function ConnectChannelCard({ onConnected }: { onConnected?: () => void }) {
  const t = useT()
  const qc = useQueryClient()
  const [waba, setWaba] = useState("")
  const [phone, setPhone] = useState("")
  const [token, setToken] = useState("")
  const [busy, setBusy] = useState(false)
  const done = () => {
    qc.invalidateQueries({ queryKey: ["channel"] })
    toast.success(t("WhatsApp number connected"))
    onConnected?.()
  }
  const embedded = async () => {
    setBusy(true)
    try {
      const res = await runEmbeddedSignup()
      await wabaApi.embeddedSignup(res)
      done()
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }
  const manual = async (e: React.FormEvent) => {
    e.preventDefault()
    if (!waba || !phone || !token) return toast.error(t("Fill in all three fields"))
    setBusy(true)
    try {
      await wabaApi.connectManual({ waba_id: waba.trim(), phone_number_id: phone.trim(), access_token: token.trim() })
      done()
    } catch (err) {
      toast.error(errorMessage(err))
    } finally {
      setBusy(false)
    }
  }
  return (
    <Card>
      <CardHeader title="Connect your WhatsApp number" description="Link a WhatsApp Business Account to start sending and receiving messages." />
      <CardBody className="space-y-5">
        {embeddedSignupEnabled() && (
          <div className="flex flex-col gap-3 rounded-xl border border-primary/30 bg-primary-soft/40 p-4 sm:flex-row sm:items-center">
            <span className="flex size-10 shrink-0 items-center justify-center rounded-xl bg-primary text-primary-fg">
              <Zap className="size-5" />
            </span>
            <div className="flex-1 text-sm">
              <p className="font-medium">{t("Continue with Facebook")}</p>
              <p className="text-muted">{t("Pick or create your business account and number in Meta's guided popup.")}</p>
            </div>
            <Button loading={busy} onClick={embedded}>
              Connect with Meta
            </Button>
          </div>
        )}
        <form onSubmit={manual} className="space-y-4">
          <p className="text-sm text-muted">
            {embeddedSignupEnabled() ? t("Or enter the credentials from your Meta app dashboard (WhatsApp → API setup).") : t("Enter the credentials from your Meta app dashboard (WhatsApp → API setup).")}
          </p>
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <Field label="WhatsApp Business Account ID" htmlFor="waba">
              <Input id="waba" value={waba} onChange={(e) => setWaba(e.target.value)} inputMode="numeric" />
            </Field>
            <Field label="Phone number ID" htmlFor="pnid">
              <Input id="pnid" value={phone} onChange={(e) => setPhone(e.target.value)} inputMode="numeric" />
            </Field>
            <Field label="Permanent access token" htmlFor="tok" className="sm:col-span-2" hint="Use a system-user token with whatsapp_business_messaging and whatsapp_business_management.">
              <Input id="tok" type="password" value={token} onChange={(e) => setToken(e.target.value)} autoComplete="off" />
            </Field>
          </div>
          <div className="flex justify-end">
            <Button type="submit" variant={embeddedSignupEnabled() ? "outline" : "primary"} loading={busy}>
              Connect number
            </Button>
          </div>
        </form>
      </CardBody>
    </Card>
  )
}

function StatusCard() {
  const t = useT()
  const qc = useQueryClient()
  const status = useQuery({ queryKey: ["channel", "status"], queryFn: wabaApi.channelStatus })
  const account = useQuery({ queryKey: ["channel", "account"], queryFn: wabaApi.get })
  const sync = useMutate(() => wabaApi.syncAppData(), { success: "Synced with Meta", invalidate: [["channel"]] })
  const disconnect = useMutate(() => wabaApi.disconnect(), { success: "WhatsApp number disconnected", invalidate: [["channel"]] })

  if (status.isLoading) return <Skeleton className="h-36 rounded-[var(--radius-lg)]" />
  if (status.error) return <ErrorState error={status.error} onRetry={() => status.refetch()} />
  if (!status.data?.connected) return <ConnectChannelCard onConnected={() => qc.invalidateQueries({ queryKey: ["channel"] })} />

  const s = status.data
  const a = account.data
  const stats = [
    { label: "Number", value: s.phone_number ?? a?.display_phone_number ?? "—" },
    { label: "Display name", value: a?.verified_name ?? "—" },
    { label: "Quality rating", value: humanize(s.quality_rating ?? a?.quality_rating ?? "unknown") },
    { label: "Messaging limit", value: humanize(s.messaging_limit ?? a?.messaging_limit_tier ?? "—") },
  ]
  return (
    <Card className="overflow-hidden">
      <div className="lagoon-pattern flex flex-col gap-4 p-5 text-white sm:flex-row sm:items-center">
        <div className="relative">
          <span className="flex size-12 items-center justify-center rounded-2xl bg-white/10">
            <Smartphone className="size-6" />
          </span>
          <span className="absolute -right-0.5 -top-0.5 flex size-3">
            <span className="absolute inline-flex size-full animate-pulse-ring rounded-full bg-primary" />
            <span className="relative inline-flex size-3 rounded-full bg-primary ring-2 ring-lagoon" />
          </span>
        </div>
        <div className="flex-1">
          <p className="flex items-center gap-2 font-display text-lg font-semibold">
            <T>Connected</T> <CheckCircle2 className="size-4 text-primary" />
          </p>
          <p className="text-sm text-lagoon-fg/80">
            {s.phone_number ?? a?.display_phone_number
              ? t("Messages to {number} arrive in the team inbox.", { number: (s.phone_number ?? a?.display_phone_number) as string })
              : t("Messages to your number arrive in the team inbox.")}
          </p>
        </div>
        <div className="flex gap-2">
          <Button variant="secondary" size="sm" loading={sync.isPending} onClick={() => sync.mutate(undefined)}>
            <RefreshCw /> Sync
          </Button>
          <Button
            variant="danger"
            size="sm"
            loading={disconnect.isPending}
            onClick={async () => {
              if (await confirm({ title: "Disconnect this number?", description: "You'll stop receiving and sending WhatsApp messages until you reconnect.", danger: true, confirmLabel: "Disconnect" }))
                disconnect.mutate(undefined)
            }}
          >
            <Link2Off /> Disconnect
          </Button>
        </div>
      </div>
      <CardBody className="grid grid-cols-2 gap-4 lg:grid-cols-4">
        {stats.map((st, i) => (
          <motion.div key={st.label} initial={{ opacity: 0, y: 6 }} animate={{ opacity: 1, y: 0 }} transition={{ delay: i * 0.05 }}>
            <p className="text-xs text-muted">{t(st.label)}</p>
            <p className="mt-0.5 truncate font-medium">{st.value}</p>
          </motion.div>
        ))}
        {!!s.issues?.length && (
          <div className="col-span-full flex gap-2 rounded-xl bg-warning-soft p-3 text-sm text-warning">
            <AlertTriangle className="mt-0.5 size-4 shrink-0" />
            <ul className="space-y-0.5">
              {s.issues.map((i) => (
                <li key={i}>{i}</li>
              ))}
            </ul>
          </div>
        )}
      </CardBody>
    </Card>
  )
}

function PictureCard() {
  const t = useT()
  const account = useQuery({ queryKey: ["channel", "account"], queryFn: wabaApi.get })
  const qc = useQueryClient()
  const ref = useRef<HTMLInputElement>(null)
  const [busy, setBusy] = useState(false)
  const syncPic = useMutate(() => wabaApi.syncPicture(), { success: "Photo synced from WhatsApp", invalidate: [["channel"]] })
  const removePic = useMutate(() => wabaApi.removePicture(), { success: "Photo removed", invalidate: [["channel"]] })
  const upload = async (file?: File) => {
    if (!file) return
    if (!["image/jpeg", "image/png"].includes(file.type)) return toast.error(t("WhatsApp accepts JPEG or PNG only"))
    setBusy(true)
    try {
      await wabaApi.uploadPicture(file)
      qc.invalidateQueries({ queryKey: ["channel"] })
      toast.success(t("Profile photo updated"))
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setBusy(false)
      if (ref.current) ref.current.value = ""
    }
  }
  if (!account.data) return null
  return (
    <Card>
      <CardHeader title="Profile photo" description="Shown to customers in WhatsApp. Square JPEG or PNG, at least 192px." />
      <CardBody className="flex flex-wrap items-center gap-4">
        <div className="relative">
          <Avatar name={account.data.verified_name ?? "Business"} src={account.data.profile_picture_url} size={72} />
          <button onClick={() => ref.current?.click()} aria-label={t("Upload photo")} className="absolute -bottom-1 -right-1 flex size-7 items-center justify-center rounded-full border-2 border-surface bg-primary text-primary-fg">
            <Camera className="size-3.5" />
          </button>
          <input ref={ref} type="file" accept="image/jpeg,image/png" hidden onChange={(e) => upload(e.target.files?.[0])} />
        </div>
        <div className="flex flex-wrap gap-2">
          <Button variant="outline" size="sm" loading={busy} onClick={() => ref.current?.click()}>
            Upload photo
          </Button>
          <Button variant="ghost" size="sm" loading={syncPic.isPending} onClick={() => syncPic.mutate(undefined)}>
            <RefreshCw /> Pull from WhatsApp
          </Button>
          {account.data.profile_picture_url && (
            <Button variant="ghost" size="sm" onClick={() => removePic.mutate(undefined)}>
              <Trash2 /> Remove
            </Button>
          )}
        </div>
      </CardBody>
    </Card>
  )
}

export function ChannelView() {
  const t = useT()
  const status = useQuery({ queryKey: ["channel", "status"], queryFn: wabaApi.channelStatus })
  const syncProfile = useMutate(() => wabaApi.syncProfile(), { success: "Profile pulled from WhatsApp", invalidate: [["channel"]] })
  const connected = !!status.data?.connected
  return (
    <>
      <PageHeader
        title="WhatsApp channel"
        description="Your connected number and the business profile customers see."
        actions={connected && <Badge tone="success" dot>{t("Live")}</Badge>}
      />
      <div className="space-y-5">
        <StatusCard />
        {connected && (
          <>
            <PictureCard />
            <SettingsFormCard
              title="Business profile"
              description="Saved straight to your WhatsApp profile."
              queryKey={["channel", "account"]}
              load={async () => (await wabaApi.get()) as Record<string, unknown> | null}
              save={(v) => wabaApi.update(v)}
              // The industry column is shared with sign-up; only Meta's categories are valid here.
              toForm={(v) => ({ ...v, vertical: VERTICALS.includes(String(v.vertical ?? "")) ? v.vertical : "" })}
              toBody={(v) => ({
                about: v.about || null,
                description: v.description || null,
                address: v.address || null,
                email: v.email || null,
                vertical: v.vertical || null,
                websites: (Array.isArray(v.websites) ? (v.websites as string[]) : []).map((w) => w.trim()).filter(Boolean).slice(0, 2),
              })}
              successMessage="Business profile saved"
              footer={
                <Button type="button" variant="ghost" loading={syncProfile.isPending} onClick={() => syncProfile.mutate(undefined)}>
                  <RefreshCw /> Pull from WhatsApp
                </Button>
              }
              fields={[
                { name: "about", label: "About", max: 139, hint: "Up to 139 characters.", full: true },
                { name: "description", label: "Description", type: "textarea", max: 512 },
                { name: "address", label: "Address", max: 256 },
                { name: "email", label: "Contact email", type: "email" },
                { name: "vertical", label: "Industry", type: "select", options: VERTICALS.map((v) => ({ value: v, label: humanize(v.toLowerCase()) })) },
                { name: "websites", label: "Websites", type: "chips", placeholder: "https://… then Enter", hint: "Up to two." },
              ]}
            />
          </>
        )}
      </div>
    </>
  )
}
