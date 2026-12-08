"use client"

import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { BellRing, Save, Send } from "lucide-react"
import { toast } from "sonner"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Switch } from "@/components/ui/switch"
import { Skeleton } from "@/components/ui/skeleton"
import { PageHeader } from "@/components/shared/page-header"
import { ErrorState } from "@/components/shared/states"
import { notificationPreferencesApi, pushApi, type NotificationPreferences } from "@/api/settings.api"
import { useMutate } from "@/hooks/use-mutate"
import { errorMessage } from "@/lib/http"

const EVENTS = [
  { key: "new_message", label: "New message in an unassigned chat" },
  { key: "assigned_to_me", label: "A conversation is assigned to me" },
  { key: "mention", label: "Someone mentions me in a note" },
  { key: "campaign_completed", label: "A campaign finishes sending" },
  { key: "order_received", label: "A new order or payment arrives" },
  { key: "call_missed", label: "I miss a WhatsApp call" },
  { key: "template_status", label: "A template is approved or rejected" },
] as const

const CHANNELS = [
  { key: "in_app", label: "In app" },
  { key: "email", label: "Email" },
  { key: "push", label: "Browser" },
] as const

type Matrix = Record<string, Record<string, boolean>>

function toMatrix(p: NotificationPreferences | null | undefined): { matrix: Matrix; sound: boolean } {
  const matrix: Matrix = {}
  for (const e of EVENTS) {
    const raw = p?.[e.key]
    const obj = raw && typeof raw === "object" ? (raw as Record<string, boolean>) : {}
    matrix[e.key] = Object.fromEntries(CHANNELS.map((c) => [c.key, obj[c.key] ?? (typeof raw === "boolean" ? raw : c.key === "in_app")]))
  }
  return { matrix, sound: p?.sound === undefined ? true : Boolean(p.sound) }
}

function PrefsEditor({ initial }: { initial: NotificationPreferences | null }) {
  const [state, setState] = useState(() => toMatrix(initial))
  const save = useMutate((b: NotificationPreferences) => notificationPreferencesApi.update(b), {
    success: "Notification preferences saved",
    invalidate: [["notification-preferences"]],
  })
  const toggle = (ev: string, ch: string, v: boolean) => setState((s) => ({ ...s, matrix: { ...s.matrix, [ev]: { ...s.matrix[ev], [ch]: v } } }))
  return (
    <Card>
      <CardHeader title="Alerts" description="Choose where each kind of alert reaches you." />
      <CardBody className="space-y-4">
        <div className="scrollbar-thin overflow-x-auto">
          <table className="w-full min-w-[520px] text-sm">
            <thead>
              <tr className="text-left text-xs text-muted">
                <th className="pb-2 font-medium">Alert</th>
                {CHANNELS.map((c) => (
                  <th key={c.key} className="w-24 pb-2 text-center font-medium">
                    {c.label}
                  </th>
                ))}
              </tr>
            </thead>
            <tbody className="divide-y divide-border">
              {EVENTS.map((e) => (
                <tr key={e.key}>
                  <td className="py-3 pr-4">{e.label}</td>
                  {CHANNELS.map((c) => (
                    <td key={c.key} className="py-3 text-center">
                      <Switch
                        label={`${e.label}: ${c.label}`}
                        checked={state.matrix[e.key][c.key]}
                        onCheckedChange={(v) => toggle(e.key, c.key, v)}
                      />
                    </td>
                  ))}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        <div className="flex items-center justify-between rounded-xl bg-surface-2/60 px-4 py-3">
          <div>
            <p className="text-sm font-medium">Play a sound</p>
            <p className="text-xs text-muted">When a new message arrives while OmniConnect is open.</p>
          </div>
          <Switch label="Play a sound" checked={state.sound} onCheckedChange={(v) => setState((s) => ({ ...s, sound: v }))} />
        </div>
        <div className="flex justify-end">
          <Button loading={save.isPending} onClick={() => save.mutate({ ...state.matrix, sound: state.sound })}>
            <Save /> Save preferences
          </Button>
        </div>
      </CardBody>
    </Card>
  )
}

function urlBase64ToUint8Array(base64: string) {
  const padding = "=".repeat((4 - (base64.length % 4)) % 4)
  const raw = atob((base64 + padding).replace(/-/g, "+").replace(/_/g, "/"))
  return Uint8Array.from(raw, (c) => c.charCodeAt(0))
}

function PushCard() {
  const vapid = process.env.NEXT_PUBLIC_VAPID_PUBLIC_KEY ?? ""
  const supported = typeof window !== "undefined" && "serviceWorker" in navigator && "PushManager" in window && "Notification" in window
  const [perm, setPerm] = useState<NotificationPermission | "unsupported">(() => (supported ? Notification.permission : "unsupported"))
  const [busy, setBusy] = useState(false)
  const test = useMutate(() => pushApi.test(), { success: "Test notification sent" })

  const enable = async () => {
    setBusy(true)
    try {
      const p = await Notification.requestPermission()
      setPerm(p)
      if (p !== "granted") throw new Error("Notifications are blocked. Allow them in your browser's site settings.")
      const reg = (await navigator.serviceWorker.getRegistration()) ?? (await navigator.serviceWorker.register("/sw.js"))
      const sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: urlBase64ToUint8Array(vapid) })
      await pushApi.subscribe(sub.toJSON())
      toast.success("Browser notifications are on")
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }

  const disable = async () => {
    setBusy(true)
    try {
      const reg = await navigator.serviceWorker.getRegistration()
      const sub = await reg?.pushManager.getSubscription()
      if (sub) {
        await pushApi.unsubscribe({ endpoint: sub.endpoint })
        await sub.unsubscribe()
      }
      toast.success("Browser notifications are off for this device")
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }

  return (
    <Card>
      <CardHeader
        title="Browser notifications"
        description="Get alerts on this device even when the tab is in the background."
        action={<Badge tone={perm === "granted" ? "success" : perm === "denied" ? "danger" : "neutral"} dot>{perm === "unsupported" ? "Not supported" : perm === "default" ? "Not set up" : perm === "granted" ? "Allowed" : "Blocked"}</Badge>}
      />
      <CardBody>
        {!supported ? (
          <p className="text-sm text-muted">This browser doesn&apos;t support web push.</p>
        ) : !vapid ? (
          <p className="text-sm text-muted">Browser push isn&apos;t configured for this workspace yet. Ask your administrator to set the push key.</p>
        ) : (
          <div className="flex flex-wrap gap-2">
            <Button loading={busy} onClick={enable}>
              <BellRing /> Turn on for this device
            </Button>
            {perm === "granted" && (
              <>
                <Button variant="outline" loading={test.isPending} onClick={() => test.mutate(undefined)}>
                  <Send /> Send a test
                </Button>
                <Button variant="ghost" onClick={disable}>
                  Turn off
                </Button>
              </>
            )}
          </div>
        )}
      </CardBody>
    </Card>
  )
}

export function NotificationPrefsView() {
  const q = useQuery({ queryKey: ["notification-preferences"], queryFn: notificationPreferencesApi.get })
  return (
    <>
      <PageHeader title="Notifications" description="Stay on top of conversations without drowning in alerts." />
      <div className="space-y-5">
        {q.isLoading ? <Skeleton className="h-96 rounded-[var(--radius-lg)]" /> : q.error ? <ErrorState error={q.error} onRetry={() => q.refetch()} /> : <PrefsEditor key={q.dataUpdatedAt} initial={q.data ?? null} />}
        <PushCard />
      </div>
    </>
  )
}
