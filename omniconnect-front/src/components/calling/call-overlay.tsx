"use client"

import { useEffect, useRef, useState } from "react"
import { AnimatePresence, motion } from "framer-motion"
import { Mic, MicOff, Pause, Phone, PhoneIncoming, PhoneOff, PhoneOutgoing, Play, X } from "lucide-react"
import { Avatar } from "@/components/ui/avatar"
import { Button } from "@/components/ui/button"
import { T, translate, useT } from "@/lib/i18n"
import { cn, humanize } from "@/lib/utils"
import { useCallManager, type ActiveCall } from "@/components/calling/call-provider"

/** mm:ss (h:mm:ss past an hour) for the live timer. */
function clock(seconds: number): string {
  const h = Math.floor(seconds / 3600)
  const m = Math.floor((seconds % 3600) / 60)
  const s = seconds % 60
  const mm = String(m).padStart(h ? 2 : 1, "0")
  const ss = String(s).padStart(2, "0")
  return h ? `${h}:${mm}:${ss}` : `${mm}:${ss}`
}

function useTimer(startMs: number | null): number {
  const [now, setNow] = useState(() => Date.now())
  useEffect(() => {
    if (!startMs) return
    const t = setInterval(() => setNow(Date.now()), 1000)
    return () => clearInterval(t)
  }, [startMs])
  return startMs ? Math.max(0, Math.floor((now - startMs) / 1000)) : 0
}

/** A soft two-tone ring while an inbound call waits (Web Audio; silently skipped if the browser blocks it). */
function useRingtone(on: boolean) {
  useEffect(() => {
    if (!on || typeof window === "undefined") return
    const Ctx = window.AudioContext ?? (window as unknown as { webkitAudioContext?: typeof AudioContext }).webkitAudioContext
    if (!Ctx) return
    let ctx: AudioContext | null = null
    try {
      ctx = new Ctx()
    } catch {
      return
    }
    const audio = ctx
    void audio.resume().catch(() => undefined)
    const ring = () => {
      if (audio.state !== "running") return
      const t0 = audio.currentTime
      for (const [offset, freq] of [
        [0, 880],
        [0.18, 660],
        [0.5, 880],
        [0.68, 660],
      ] as const) {
        const osc = audio.createOscillator()
        const gain = audio.createGain()
        osc.frequency.value = freq
        gain.gain.setValueAtTime(0.0001, t0 + offset)
        gain.gain.exponentialRampToValueAtTime(0.08, t0 + offset + 0.02)
        gain.gain.exponentialRampToValueAtTime(0.0001, t0 + offset + 0.16)
        osc.connect(gain).connect(audio.destination)
        osc.start(t0 + offset)
        osc.stop(t0 + offset + 0.17)
      }
    }
    ring()
    const timer = setInterval(ring, 2500)
    return () => {
      clearInterval(timer)
      void audio.close().catch(() => undefined)
    }
  }, [on])
}

/** Plays the customer's audio. Re-binds whenever a fresh remote stream arrives. */
function RemoteAudio({ stream, muted }: { stream: MediaStream | null; muted: boolean }) {
  const ref = useRef<HTMLAudioElement>(null)
  useEffect(() => {
    const el = ref.current
    if (!el) return
    el.srcObject = stream
    if (stream) void el.play().catch(() => undefined)
  }, [stream])
  return <audio ref={ref} autoPlay playsInline muted={muted} className="hidden" aria-hidden />
}

function statusLine(call: ActiveCall, connection: RTCPeerConnectionState, onHold: boolean, seconds: number): string {
  if (call.direction === "inbound" && call.status === "ringing") return translate("Incoming WhatsApp call")
  if (!call.id) return translate("Starting call…")
  if (call.status === "answered") {
    if (onHold) return `${translate("On hold")} · ${clock(seconds)}`
    if (connection === "failed") return translate("Audio connection failed")
    if (connection === "disconnected") return `${translate("Reconnecting audio…")} · ${clock(seconds)}`
    if (connection !== "connected") return `${translate("Connecting audio…")} · ${clock(seconds)}`
    return clock(seconds)
  }
  return translate(call.status === "ringing" ? "Ringing…" : "Calling…")
}

function ControlButton({ label, active, onClick, children }: { label: string; active?: boolean; onClick: () => void; children: React.ReactNode }) {
  const t = useT()
  return (
    <button
      type="button"
      onClick={onClick}
      aria-pressed={active}
      aria-label={t(label)}
      title={t(label)}
      className={cn(
        "flex size-11 items-center justify-center rounded-full transition-colors [&_svg]:size-5",
        active ? "bg-fg text-surface" : "bg-surface-2 text-fg hover:bg-primary-soft",
      )}
    >
      {children}
    </button>
  )
}

function IncomingCard({ call, busy, onAccept, onDecline, compact }: { call: ActiveCall; busy: boolean; onAccept: () => void; onDecline: () => void; compact?: boolean }) {
  const t = useT()
  return (
    <div className="flex items-center gap-3">
      <span className="relative flex shrink-0">
        <span className="absolute inset-0 animate-pulse-ring rounded-full bg-primary" />
        <Avatar name={call.contactName} size={compact ? 36 : 44} className="relative" />
      </span>
      <div className="min-w-0 flex-1">
        <p className="truncate font-medium">{call.contactName}</p>
        <p className="truncate text-xs text-muted">
          {t(compact ? "Also calling" : "Incoming WhatsApp call")}
          {call.contactPhone && call.contactPhone !== call.contactName ? ` · ${call.contactPhone}` : ""}
        </p>
      </div>
      <Button size={compact ? "icon-sm" : "icon"} variant="danger" className="rounded-full" aria-label="Decline" title={t("Decline")} onClick={onDecline} disabled={busy}>
        <PhoneOff />
      </Button>
      <Button size={compact ? "icon-sm" : "icon"} className="rounded-full" aria-label="Accept" title={t("Accept")} onClick={onAccept} loading={busy}>
        <Phone />
      </Button>
    </div>
  )
}

/** Global call UI: ringing card, in-call controls, call-waiting and the end-of-call summary. Mounted in the app shell. */
export function CallOverlay() {
  const t = useT()
  const m = useCallManager()
  const { active, waiting, ended, busy, muted, onHold, connectionState, remoteStream } = m
  const ringing = !!active && active.direction === "inbound" && active.status === "ringing"
  const seconds = useTimer(active?.answeredAtMs ?? null)
  useRingtone(ringing && !busy && m.callSound)

  return (
    <>
      <RemoteAudio stream={remoteStream} muted={onHold} />
      <div className="pointer-events-none fixed inset-x-3 bottom-3 z-[70] flex flex-col items-end gap-2 sm:inset-x-auto sm:right-5 sm:bottom-5 sm:w-[360px]" aria-live="polite">
        <AnimatePresence initial={false}>
          {waiting.map((w) => (
            <motion.div
              key={w.id}
              layout
              initial={{ opacity: 0, y: 12 }}
              animate={{ opacity: 1, y: 0 }}
              exit={{ opacity: 0, y: 12 }}
              className="pointer-events-auto w-full rounded-[var(--radius-lg)] border border-border bg-surface p-3 shadow-float"
            >
              <IncomingCard compact call={w} busy={busy} onAccept={() => void m.accept(w.id ?? undefined)} onDecline={() => void m.decline(w.id ?? undefined)} />
            </motion.div>
          ))}

          {active && (
            <motion.div
              key={`active-${active.id ?? "new"}`}
              layout
              role={ringing ? "alertdialog" : "region"}
              aria-label={t(ringing ? "Incoming call from {name}" : "Call with {name}", { name: active.contactName })}
              initial={{ opacity: 0, y: 16, scale: 0.98 }}
              animate={{ opacity: 1, y: 0, scale: 1 }}
              exit={{ opacity: 0, y: 16, scale: 0.98 }}
              className="pointer-events-auto w-full rounded-[var(--radius-lg)] border border-primary/30 bg-surface p-4 shadow-float"
            >
              {ringing ? (
                <IncomingCard call={active} busy={busy} onAccept={() => void m.accept()} onDecline={() => void m.decline()} />
              ) : (
                <div className="space-y-4">
                  <div className="flex items-center gap-3">
                    <span className="flex size-11 shrink-0 items-center justify-center rounded-full bg-primary-soft text-primary">
                      {active.direction === "inbound" ? <PhoneIncoming className="size-5" /> : <PhoneOutgoing className="size-5" />}
                    </span>
                    <div className="min-w-0 flex-1">
                      <p className="truncate font-medium">{active.contactName}</p>
                      <p
                        className={cn("truncate text-xs tabular-nums", connectionState === "failed" && active.status === "answered" ? "text-danger" : "text-muted")}
                      >
                        {statusLine(active, connectionState, onHold, seconds)}
                      </p>
                    </div>
                  </div>
                  {m.recording && (
                    <p className="rounded-lg bg-info-soft px-3 py-2 text-xs">
                      <T>This call is being written out. Tell the customer at the start.</T>
                    </p>
                  )}
                  <div className="flex items-center justify-center gap-3">
                    <ControlButton label={muted ? "Unmute" : "Mute"} active={muted} onClick={m.toggleMute}>
                      {muted ? <MicOff /> : <Mic />}
                    </ControlButton>
                    <ControlButton label={onHold ? "Resume" : "Hold (pauses audio both ways)"} active={onHold} onClick={m.toggleHold}>
                      {onHold ? <Play /> : <Pause />}
                    </ControlButton>
                    <button
                      type="button"
                      onClick={() => void m.hangUp()}
                      aria-label={t("Hang up")}
                      title={t("Hang up")}
                      className="flex h-11 items-center justify-center gap-2 rounded-full bg-danger px-5 text-sm font-medium text-white transition hover:brightness-110 [&_svg]:size-5"
                    >
                      <PhoneOff /> {t(active.status === "answered" ? "Hang up" : "Cancel")}
                    </button>
                  </div>
                </div>
              )}
            </motion.div>
          )}

          {!active && ended && (
            <motion.div
              key={`ended-${ended.call.id ?? "x"}`}
              layout
              initial={{ opacity: 0, y: 12 }}
              animate={{ opacity: 1, y: 0 }}
              exit={{ opacity: 0, y: 12 }}
              className="pointer-events-auto flex w-full items-center gap-3 rounded-[var(--radius-lg)] border border-border bg-surface p-3 shadow-float"
            >
              <span className="flex size-9 shrink-0 items-center justify-center rounded-full bg-surface-2 text-muted">
                <PhoneOff className="size-4" />
              </span>
              <div className="min-w-0 flex-1">
                <p className="truncate text-sm font-medium">{ended.call.contactName}</p>
                <p className="truncate text-xs text-muted">
                  {endedLabel(ended.status)}
                  {ended.durationSeconds > 0 ? ` · ${clock(ended.durationSeconds)}` : ""}
                  {ended.error ? ` · ${ended.error}` : ""}
                </p>
              </div>
              <Button size="icon-sm" variant="ghost" aria-label="Dismiss" onClick={m.dismissEnded}>
                <X />
              </Button>
            </motion.div>
          )}
        </AnimatePresence>
      </div>
    </>
  )
}

function endedLabel(status: string): string {
  switch (status) {
    case "ended":
      return translate("Call ended")
    case "missed":
      return translate("Not answered")
    case "rejected":
      return translate("Declined")
    case "failed":
      return translate("Call failed")
    default:
      return translate(humanize(status))
  }
}
