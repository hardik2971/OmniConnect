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
import {
  notificationPreferencesApi,
  pushApi,
  type NotificationEvent,
  type NotificationPreferences,
  type NotificationPreferencesBody,
  type NotificationType,
} from "@/api/settings.api"
import { callingApi } from "@/api/calling.api"
import { useMutate } from "@/hooks/use-mutate"
import { errorMessage } from "@/lib/http"
import { useT } from "@/lib/i18n"
import { cn } from "@/lib/utils"

const EVENTS: { key: NotificationEvent; label: string }[] = [
  { key: "chat_initiated", label: "A new chat starts" },
  { key: "msg_received", label: "A customer sends a message in my chats" },
  { key: "assigned_agent", label: "A conversation is assigned to me" },
  { key: "assigned_team", label: "A conversation is assigned to my team" },
  { key: "assigned_message", label: "A message arrives in a chat assigned to me" },
]

const TYPES: { key: NotificationType; label: string }[] = [
  { key: "conversation", label: "Conversations and assignments" },
  { key: "call", label: "WhatsApp calls" },
  { key: "template", label: "Template approvals" },
  { key: "order", label: "Orders" },
  { key: "payment", label: "Payments" },
  { key: "campaign", label: "Campaigns" },
  { key: "automation", label: "Automations" },
  { key: "appointment", label: "Appointments" },
  { key: "system", label: "Account and system" },
]

type State = Required<NotificationPreferencesBody>

function toState(p: NotificationPreferences | null | undefined): State {
  const events = {} as State["events"]
  for (const e of EVENTS) events[e.key] = { desktop: p?.events?.[e.key]?.desktop ?? true, sound: p?.events?.[e.key]?.sound ?? true }
  return {
    in_app_enabled: p?.in_app_enabled ?? true,
    allow_desktop: p?.allow_desktop ?? true,
    allow_sound: p?.allow_sound ?? true,
    call_sound: p?.call_sound ?? true,
    available_to_take_calls: p?.available_to_take_calls ?? true,
    muted_types: Array.isArray(p?.muted_types) ? p.muted_types : [],
    events,
  }
}

function Row({ title, hint, children }: { title: string; hint?: string; children: React.ReactNode }) {
  const t = useT()
  return (
    <div className="flex items-center justify-between gap-4 rounded-xl bg-surface-2/60 px-4 py-3">
      <div>
        <p className="text-sm font-medium">{t(title)}</p>
        {hint && <p className="text-xs text-muted">{t(hint)}</p>}
      </div>
      {children}
    </div>
  )
}

function PrefsEditor({ initial }: { initial: NotificationPreferences | null }) {
  const t = useT()
  const [state, setState] = useState<State>(() => toState(initial))
  // Call settings only matter to members who can answer WhatsApp calls.
  const perms = useQuery({ queryKey: ["calls", "permissions"], queryFn: callingApi.permissions })
  const save = useMutate((b: NotificationPreferencesBody) => notificationPreferencesApi.update(b), {
    success: "Notification preferences saved",
    // The call overlay reads availability and the ringtone from /calling/permissions.
    invalidate: [["notification-preferences"], ["calls", "permissions"]],
  })
  const setEvent = (ev: NotificationEvent, ch: "desktop" | "sound", v: boolean) =>
    setState((s) => ({ ...s, events: { ...s.events, [ev]: { ...s.events[ev], [ch]: v } } }))
  const setType = (t: NotificationType, shown: boolean) =>
    setState((s) => ({ ...s, muted_types: shown ? s.muted_types.filter((x) => x !== t) : [...s.muted_types.filter((x) => x !== t), t] }))

  return (
    <>
      <Card>
        <CardHeader title="Where alerts reach you" />
        <CardBody className="space-y-3">
          <Row title="Notification bell" hint="Alerts inside OmniConnect.">
            <Switch label={t("Notification bell")} checked={state.in_app_enabled} onCheckedChange={(v) => setState((s) => ({ ...s, in_app_enabled: v }))} />
          </Row>
          <Row title="Push notifications" hint="On every browser and phone where you turned them on.">
            <Switch label={t("Push notifications")} checked={state.allow_desktop} onCheckedChange={(v) => setState((s) => ({ ...s, allow_desktop: v }))} />
          </Row>
          <Row title="Play a sound with push notifications" hint="Otherwise they arrive silently.">
            <Switch label={t("Push sound")} checked={state.allow_sound} onCheckedChange={(v) => setState((s) => ({ ...s, allow_sound: v }))} />
          </Row>
        </CardBody>
      </Card>

      {perms.data?.can_answer_calls && (
        <Card>
          <CardHeader title="WhatsApp calls" description="How incoming customer calls reach you in OmniConnect." />
          <CardBody className="space-y-3">
            <Row title="Available to take calls" hint="When off, new incoming calls don't ring for you. Other available teammates still get them.">
              <Switch
                label={t("Available to take calls")}
                checked={state.available_to_take_calls}
                onCheckedChange={(v) => setState((s) => ({ ...s, available_to_take_calls: v }))}
              />
            </Row>
            <Row title="Ringtone for incoming calls" hint="Play a ring in this browser while a call waits. Otherwise only the call card appears.">
              <Switch
                label={t("Ringtone for incoming calls")}
                checked={state.call_sound}
                disabled={!state.available_to_take_calls}
                onCheckedChange={(v) => setState((s) => ({ ...s, call_sound: v }))}
              />
            </Row>
          </CardBody>
        </Card>
      )}

      <Card>
        <CardHeader title="Chat alerts" description="Which chat events send a push notification, and whether it makes a sound." />
        <CardBody>
          <div className={cn("scrollbar-thin overflow-x-auto transition-opacity", !state.allow_desktop && "pointer-events-none opacity-50")}>
            <table className="w-full min-w-[480px] text-sm">
              <thead>
                <tr className="text-left text-xs text-muted">
                  <th className="pb-2 font-medium">{t("Event")}</th>
                  <th className="w-24 pb-2 text-center font-medium">{t("Push")}</th>
                  <th className="w-24 pb-2 text-center font-medium">{t("Sound")}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-border">
                {EVENTS.map((e) => (
                  <tr key={e.key}>
                    <td className="py-3 pr-4">{t(e.label)}</td>
                    <td className="py-3 text-center">
                      <Switch label={t("{event}: push", { event: t(e.label) })} checked={state.events[e.key].desktop} onCheckedChange={(v) => setEvent(e.key, "desktop", v)} />
                    </td>
                    <td className="py-3 text-center">
                      <Switch
                        label={t("{event}: sound", { event: t(e.label) })}
                        checked={state.events[e.key].sound}
                        disabled={!state.allow_sound || !state.events[e.key].desktop}
                        onCheckedChange={(v) => setEvent(e.key, "sound", v)}
                      />
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </CardBody>
      </Card>

      <Card>
        <CardHeader title="Alert types" description="Turn a type off to keep it out of your bell and off your devices." />
        <CardBody className={cn("grid grid-cols-1 gap-2 sm:grid-cols-2", !state.in_app_enabled && !state.allow_desktop && "pointer-events-none opacity-50")}>
          {TYPES.map((ty) => (
            <div key={ty.key} className="flex items-center justify-between rounded-lg border border-border px-3 py-2">
              <span className="text-sm">{t(ty.label)}</span>
              <Switch label={t(ty.label)} checked={!state.muted_types.includes(ty.key)} onCheckedChange={(v) => setType(ty.key, v)} />
            </div>
          ))}
        </CardBody>
      </Card>

      <div className="flex justify-end">
        <Button loading={save.isPending} onClick={() => save.mutate(state)}>
          <Save /> Save preferences
        </Button>
      </div>
    </>
  )
}

function urlBase64ToUint8Array(base64: string) {
  const padding = "=".repeat((4 - (base64.length % 4)) % 4)
  const raw = atob((base64 + padding).replace(/-/g, "+").replace(/_/g, "/"))
  return Uint8Array.from(raw, (c) => c.charCodeAt(0))
}

function PushCard({ serverKey }: { serverKey?: string | null }) {
  const t = useT()
  const vapid = serverKey || process.env.NEXT_PUBLIC_VAPID_PUBLIC_KEY || ""
  const supported = typeof window !== "undefined" && "serviceWorker" in navigator && "PushManager" in window && "Notification" in window
  const [perm, setPerm] = useState<NotificationPermission | "unsupported">(() => (supported ? Notification.permission : "unsupported"))
  const [busy, setBusy] = useState(false)
  const test = useMutate(() => pushApi.test(), { success: "Test notification sent" })

  const enable = async () => {
    setBusy(true)
    try {
      const p = await Notification.requestPermission()
      setPerm(p)
      if (p !== "granted") throw new Error(t("Notifications are blocked. Allow them in your browser's site settings."))
      const reg = (await navigator.serviceWorker.getRegistration()) ?? (await navigator.serviceWorker.register("/sw.js"))
      const sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: urlBase64ToUint8Array(vapid) })
      await pushApi.subscribe(sub.toJSON())
      toast.success(t("Browser notifications are on"))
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
      toast.success(t("Browser notifications are off for this device"))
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
        action={<Badge tone={perm === "granted" ? "success" : perm === "denied" ? "danger" : "neutral"} dot>{t(perm === "unsupported" ? "Not supported" : perm === "default" ? "Not set up" : perm === "granted" ? "Allowed" : "Blocked")}</Badge>}
      />
      <CardBody>
        {!supported ? (
          <p className="text-sm text-muted">{t("This browser doesn't support web push.")}</p>
        ) : !vapid ? (
          <p className="text-sm text-muted">{t("Browser push isn't configured for this workspace yet. Ask your administrator to set the push key.")}</p>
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
        <PushCard serverKey={q.data?.vapid_public_key} />
      </div>
    </>
  )
}
