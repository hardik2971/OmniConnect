"use client"

import { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState, type ReactNode } from "react"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import { toast } from "sonner"
import { callingApi } from "@/api/calling.api"
import { useCallRecording } from "@/hooks/use-call-recording"
import { env } from "@/lib/env"
import { translate } from "@/lib/i18n"
import { ApiError, errorMessage } from "@/lib/http"
import {
  answerOfferAndGatherIce,
  applyRemoteAnswer,
  createOfferAndGatherIce,
  createPeerSession,
  describeCallSetupError,
  setMicEnabled,
  type PeerSession,
} from "@/lib/webrtc"
import { onRealtime } from "@/providers/realtime"
import { useAuthStore } from "@/store/auth-store"
import type { Call, CallUpdatedEvent } from "@/types/models"

// ─── Types ───────────────────────────────────────────────────────────────────

export type CallDirection = "inbound" | "outbound"

export interface ActiveCall {
  /** Server call id. Null while an outgoing call is still being set up (mic + offer + /initiate). */
  id: string | null
  direction: CallDirection
  status: string
  conversationId: string | null
  contactName: string
  contactPhone: string
  /** Assigned/answering agent (inbound calls). */
  agentName: string | null
  /** When the call was picked up (epoch ms): drives the timer. */
  answeredAtMs: number | null
  /** Caller's SDP offer (inbound). */
  offerSdp: string | null
  /** Started (ms) — used to ignore stale ringing rows. */
  startedAtMs: number
}

export interface EndedCall {
  call: ActiveCall
  status: string
  durationSeconds: number
  error?: string | null
}

export interface StartCallInput {
  contactId?: string
  phone?: string
  conversationId?: string | null
  contactName?: string
  contactPhone?: string
}

interface CallManager {
  /** The call that owns the audio (or the one ringing in front of the agent). */
  active: ActiveCall | null
  /** More inbound calls ringing while `active` is busy ("call waiting"). */
  waiting: ActiveCall[]
  /** Mic + SDP handshake in flight (accept / place). */
  busy: boolean
  ended: EndedCall | null
  canAnswer: boolean
  /** Settings › Notifications › "Available to take calls": new inbound calls ring here only when on. */
  available: boolean
  /** Settings › Notifications › "Ringtone for incoming calls". */
  callSound: boolean
  canCall: boolean
  startCall: (input: StartCallInput) => Promise<void>
  accept: (id?: string) => Promise<void>
  /** Answer a ringing call shown elsewhere (e.g. the calls page list). */
  answerCall: (call: Call) => Promise<void>
  decline: (id?: string) => Promise<void>
  hangUp: () => Promise<void>
  muted: boolean
  toggleMute: () => void
  onHold: boolean
  toggleHold: () => void
  remoteStream: MediaStream | null
  /** Both sides are being recorded to write the call out. */
  recording: boolean
  connectionState: RTCPeerConnectionState
  dismissEnded: () => void
}

const TERMINAL = new Set(["ended", "missed", "rejected", "failed"])
/** Ringing rows older than this are stale (the hang-up webhook was lost) and never ring. */
const STALE_RING_MS = 90_000
const REALTIME_ENABLED = !!env.reverb.key
/** Poll the active call this often: fast without realtime, as a safety net with it. */
const ACTIVE_POLL_MS = REALTIME_ENABLED ? 8_000 : 2_000
/** Without realtime, look for new inbound calls this often. */
const INCOMING_POLL_MS = 4_000

const CallContext = createContext<CallManager | null>(null)

export function useCallManager(): CallManager {
  const ctx = useContext(CallContext)
  if (!ctx) throw new Error("useCallManager() must be used inside <CallProvider>")
  return ctx
}

function fromServer(c: Call): ActiveCall {
  return {
    id: c.id,
    direction: c.direction,
    status: c.status,
    conversationId: c.conversation_id ?? null,
    contactName: c.contact?.name || c.contact?.phone || "Unknown caller",
    contactPhone: c.contact?.phone ?? "",
    agentName: c.agent?.name ?? null,
    answeredAtMs: c.status === "answered" ? (c.answered_at ? Date.parse(c.answered_at) : Date.now()) : null,
    offerSdp: c.offer_sdp ?? null,
    startedAtMs: Date.parse(c.started_at ?? c.created_at) || Date.now(),
  }
}

function elapsedSeconds(call: ActiveCall): number {
  return call.answeredAtMs ? Math.max(0, Math.floor((Date.now() - call.answeredAtMs) / 1000)) : 0
}

// ─── Provider ────────────────────────────────────────────────────────────────

export function CallProvider({ children }: { children: ReactNode }) {
  const qc = useQueryClient()
  const token = useAuthStore((s) => s.token)
  const myId = useAuthStore((s) => s.user?.id)

  const perms = useQuery({ queryKey: ["calls", "permissions"], queryFn: callingApi.permissions, enabled: !!token, staleTime: 5 * 60_000 })
  const canAnswer = !!perms.data?.can_answer_calls
  // Missing flags (older API) mean "on", matching the API defaults.
  const available = perms.data?.available_to_take_calls !== false
  const callSound = perms.data?.call_sound !== false
  /** Only members who can answer and are available are rung for new inbound calls. */
  const ringsHere = canAnswer && available
  const canCall = !!perms.data?.can_make_calls

  const [active, setActive] = useState<ActiveCall | null>(null)
  const [waiting, setWaiting] = useState<ActiveCall[]>([])
  const [busy, setBusy] = useState(false)
  const [ended, setEnded] = useState<EndedCall | null>(null)
  const [muted, setMuted] = useState(false)
  const [onHold, setOnHold] = useState(false)
  const [remoteStream, setRemoteStream] = useState<MediaStream | null>(null)
  const [localStream, setLocalStream] = useState<MediaStream | null>(null)
  const [connectionState, setConnectionState] = useState<RTCPeerConnectionState>("new")

  const peerRef = useRef<PeerSession | null>(null)
  const activeRef = useRef<ActiveCall | null>(null)
  const waitingRef = useRef<ActiveCall[]>([])
  /** Calls this tab already finished/declined: late polls/events must not ring them again. */
  const doneIdsRef = useRef<Set<string>>(new Set())
  /** Answer SDPs that arrived before /initiate returned the call id. */
  const pendingAnswerRef = useRef<Map<string, string>>(new Map())
  /** The agent hung up while an outgoing call was still being set up. */
  const cancelSetupRef = useRef(false)
  const acceptingRef = useRef<string | null>(null)
  const recording = !!perms.data?.transcribe_calls && active?.status === "answered" && !!localStream && !!remoteStream
  useCallRecording(recording ? active.id : null, localStream, remoteStream, onHold)

  const commitActive = useCallback((next: ActiveCall | null) => {
    activeRef.current = next
    setActive(next)
  }, [])
  const commitWaiting = useCallback((fn: (prev: ActiveCall[]) => ActiveCall[]) => {
    waitingRef.current = fn(waitingRef.current)
    setWaiting(waitingRef.current)
  }, [])

  const teardownPeer = useCallback(() => {
    peerRef.current?.cleanup()
    peerRef.current = null
    setLocalStream(null)
    setRemoteStream(null)
    setConnectionState("new")
    setMuted(false)
    setOnHold(false)
  }, [])

  const attachPeer = useCallback((peer: PeerSession) => {
    peerRef.current = peer
    setLocalStream(peer.localStream)
    // The stream with the customer's sound comes with their track; an empty one is nothing to play.
    if (peer.remoteStream.getTracks().length) setRemoteStream(new MediaStream(peer.remoteStream.getTracks()))
    setConnectionState(peer.pc.connectionState)
    peer.pc.addEventListener("connectionstatechange", () => {
      if (peerRef.current === peer) setConnectionState(peer.pc.connectionState)
    })
  }, [])

  /** Local end of the call: freeze it into a short summary, release mic + peer. */
  const finishLocal = useCallback(
    (call: ActiveCall, status: string, error?: string | null) => {
      if (call.id) doneIdsRef.current.add(call.id)
      teardownPeer()
      commitActive(null)
      setEnded({ call: { ...call, status }, status, durationSeconds: elapsedSeconds(call), error })
      qc.invalidateQueries({ queryKey: ["calls"] })
    },
    [commitActive, qc, teardownPeer],
  )

  const applyAnswerSdp = useCallback(async (callId: string, sdp: string) => {
    const peer = peerRef.current
    if (!peer || activeRef.current?.id !== callId) {
      pendingAnswerRef.current.set(callId, sdp)
      return
    }
    try {
      await applyRemoteAnswer(peer.pc, sdp)
    } catch (e) {
      toast.error(translate("Couldn't connect the call audio"), { description: errorMessage(e) })
    }
  }, [])

  /** Reconciles a server view of a call (realtime event or poll) with local state. */
  const handleServerCall = useCallback(
    (call: Call, extra?: { sdp?: string; sdpOmitted?: boolean }) => {
      const current = activeRef.current
      const terminal = TERMINAL.has(call.status)

      if (current && current.id === call.id) {
        if (terminal) {
          finishLocal(current, call.status, call.error)
          return
        }
        // Someone else picked up the call that was ringing here.
        if (
          current.direction === "inbound" &&
          call.status === "answered" &&
          !current.answeredAtMs &&
          acceptingRef.current !== call.id &&
          call.agent?.id &&
          call.agent.id !== myId
        ) {
          doneIdsRef.current.add(call.id)
          teardownPeer()
          commitActive(null)
          toast(translate("{agent} answered the call from {contact}", { agent: call.agent.name, contact: current.contactName }))
          return
        }
        if (current.direction === "outbound") {
          const sdp = extra?.sdp ?? call.answer_sdp
          if (sdp) void applyAnswerSdp(call.id, sdp)
          else if (extra?.sdpOmitted) void callingApi.call(call.id).then((c) => (c.answer_sdp ? applyAnswerSdp(call.id, c.answer_sdp) : undefined)).catch(() => undefined)
        }
        const justAnswered = call.status === "answered" && !current.answeredAtMs
        commitActive({
          ...current,
          status: call.status,
          agentName: call.agent?.name ?? current.agentName,
          answeredAtMs: justAnswered ? Date.now() : current.answeredAtMs,
          offerSdp: current.offerSdp ?? call.offer_sdp ?? null,
        })
        return
      }

      // A queued (call-waiting) call changed.
      if (waitingRef.current.some((w) => w.id === call.id)) {
        if (terminal || call.status === "answered") commitWaiting((prev) => prev.filter((w) => w.id !== call.id))
        else commitWaiting((prev) => prev.map((w) => (w.id === call.id ? { ...w, status: call.status, offerSdp: w.offerSdp ?? call.offer_sdp ?? null } : w)))
        return
      }

      // Meta's answer can beat /initiate's response (our outgoing call has no id yet): keep it for later.
      if (call.direction === "outbound" && current && !current.id && current.direction === "outbound") {
        const sdp = extra?.sdp ?? call.answer_sdp
        if (sdp) pendingAnswerRef.current.set(call.id, sdp)
        return
      }

      // A new inbound call ringing.
      if (call.direction !== "inbound" || call.status !== "ringing" || !ringsHere) return
      if (doneIdsRef.current.has(call.id)) return
      const ringing = fromServer(call)
      if (Date.now() - ringing.startedAtMs > STALE_RING_MS) return
      if (current) {
        commitWaiting((prev) => (prev.some((w) => w.id === call.id) ? prev : [...prev, ringing]))
        return
      }
      setEnded(null)
      commitActive(ringing)
    },
    [applyAnswerSdp, ringsHere, commitActive, commitWaiting, finishLocal, myId, teardownPeer],
  )

  // ── Realtime ──────────────────────────────────────────────────────────────
  useEffect(
    () =>
      onRealtime("call.updated", (raw) => {
        const p = raw as CallUpdatedEvent
        if (p?.type === "permission") {
          if (p.response === "accept") toast.success(translate("The customer allowed calls. You can call them now."))
          return
        }
        if (p?.call) handleServerCall(p.call, { sdp: p.sdp_type === "answer" ? p.sdp : undefined, sdpOmitted: p.sdp_omitted })
      }),
    [handleServerCall],
  )

  // ── Polling fallback ──────────────────────────────────────────────────────
  // GET /calling/calls/{id} while a call is active: the only channel without realtime, a safety net with it.
  const activeId = active?.id ?? null
  useEffect(() => {
    if (!activeId) return
    let stopped = false
    const tick = async () => {
      try {
        const c = await callingApi.call(activeId)
        if (!stopped && activeRef.current?.id === activeId) handleServerCall(c)
      } catch (e) {
        // The call vanished (deleted / not ours): drop it locally.
        const current = activeRef.current
        if (!stopped && e instanceof ApiError && e.status === 404 && current?.id === activeId) finishLocal(current, "ended")
      }
    }
    const timer = setInterval(() => void tick(), ACTIVE_POLL_MS)
    return () => {
      stopped = true
      clearInterval(timer)
    }
  }, [activeId, finishLocal, handleServerCall])

  // Without realtime, new inbound calls are discovered by polling the ringing list.
  useEffect(() => {
    if (REALTIME_ENABLED || !ringsHere || !token) return
    let stopped = false
    const tick = async () => {
      try {
        const res = await callingApi.calls({ direction: "inbound", status: "ringing", per_page: 5 })
        if (!stopped) for (const c of res.items) handleServerCall(c)
      } catch {
        /* next tick */
      }
    }
    void tick()
    const timer = setInterval(() => void tick(), INCOMING_POLL_MS)
    return () => {
      stopped = true
      clearInterval(timer)
    }
  }, [ringsHere, token, handleServerCall])

  // ── Actions ───────────────────────────────────────────────────────────────

  const startCall = useCallback<CallManager["startCall"]>(
    async (input) => {
      if (activeRef.current) {
        toast.error(translate("Finish the current call first"))
        return
      }
      if (!input.contactId && !input.phone) {
        toast.error(translate("Choose a contact or enter a phone number"))
        return
      }
      cancelSetupRef.current = false
      setEnded(null)
      const draft: ActiveCall = {
        id: null,
        direction: "outbound",
        status: "initiated",
        conversationId: input.conversationId ?? null,
        contactName: input.contactName || input.contactPhone || input.phone || "Customer",
        contactPhone: input.contactPhone ?? input.phone ?? "",
        agentName: null,
        answeredAtMs: null,
        offerSdp: null,
        startedAtMs: Date.now(),
      }
      commitActive(draft)
      setBusy(true)
      try {
        let peer: PeerSession
        try {
          peer = await createPeerSession((s) => setRemoteStream(s))
        } catch (e) {
          const { title, description } = describeCallSetupError(e)
          toast.error(title, { description })
          commitActive(null)
          return
        }
        attachPeer(peer)

        let sdp: string
        try {
          sdp = await createOfferAndGatherIce(peer.pc)
        } catch (e) {
          teardownPeer()
          commitActive(null)
          toast.error(translate("Couldn't prepare the call"), { description: errorMessage(e) })
          return
        }
        if (cancelSetupRef.current) {
          teardownPeer()
          commitActive(null)
          return
        }

        let result
        try {
          result = await callingApi.initiate({ contact_id: input.contactId, phone: input.contactId ? undefined : input.phone, sdp })
        } catch (e) {
          teardownPeer()
          commitActive(null)
          toast.error(translate("Couldn't place the call"), { description: errorMessage(e) })
          return
        }

        if (result.permission_requested || !result.call) {
          teardownPeer()
          commitActive(null)
          toast.message(translate("Call permission requested"), { description: translate(result.message ?? "The customer must allow calls before you can call them.") })
          return
        }
        const call = result.call
        if (TERMINAL.has(call.status)) {
          teardownPeer()
          commitActive(null)
          doneIdsRef.current.add(call.id)
          toast.error(translate("The call couldn't be placed"), { description: call.error ?? undefined })
          qc.invalidateQueries({ queryKey: ["calls"] })
          return
        }
        const placed: ActiveCall = { ...draft, ...fromServer(call), contactName: call.contact?.name || draft.contactName, answeredAtMs: null }
        commitActive(placed)
        qc.invalidateQueries({ queryKey: ["calls"] })

        // The agent hung up while we were placing it.
        if (cancelSetupRef.current) {
          finishLocal(placed, "missed")
          void callingApi.end(call.id).catch(() => undefined)
          return
        }
        const early = pendingAnswerRef.current.get(call.id) ?? call.answer_sdp
        pendingAnswerRef.current.delete(call.id)
        if (early) await applyAnswerSdp(call.id, early)
      } finally {
        setBusy(false)
      }
    },
    [applyAnswerSdp, attachPeer, commitActive, finishLocal, qc, teardownPeer],
  )

  const acceptCall = useCallback(
    async (call: ActiveCall) => {
      if (call.direction !== "inbound" || !call.id) return
      const id = call.id
      acceptingRef.current = id
      setBusy(true)
      try {
        let offer = call.offerSdp
        if (!offer) {
          try {
            offer = (await callingApi.call(id)).offer_sdp ?? null
          } catch {
            offer = null
          }
        }
        if (!offer) {
          toast.error(translate("This call can't be answered here"), { description: translate("WhatsApp didn't send the audio details for this call. Ask the customer to call again.") })
          return
        }

        let peer: PeerSession
        try {
          peer = await createPeerSession((s) => setRemoteStream(s))
        } catch (e) {
          // Keep ringing: the agent can fix the mic permission and accept again, or decline.
          const { title, description } = describeCallSetupError(e)
          toast.error(title, { description })
          return
        }
        attachPeer(peer)

        let answerSdp: string
        try {
          answerSdp = await answerOfferAndGatherIce(peer.pc, offer)
        } catch (e) {
          teardownPeer()
          toast.error(translate("Couldn't connect the call audio"), { description: errorMessage(e) })
          return
        }

        try {
          const answered = await callingApi.answer(id, { sdp: answerSdp })
          const cur = activeRef.current
          if (cur?.id === id) {
            commitActive({ ...cur, status: answered.status, agentName: answered.agent?.name ?? cur.agentName, answeredAtMs: cur.answeredAtMs ?? Date.now() })
          }
          qc.invalidateQueries({ queryKey: ["calls"] })
        } catch (e) {
          teardownPeer()
          toast.error(translate("Couldn't answer the call"), { description: errorMessage(e) })
          // Gone (answered elsewhere / hung up): drop it; otherwise it keeps ringing.
          try {
            const fresh = await callingApi.call(id)
            if (fresh.status !== "ringing" && activeRef.current?.id === id) {
              doneIdsRef.current.add(id)
              commitActive(null)
            }
          } catch {
            /* keep ringing */
          }
        }
      } finally {
        acceptingRef.current = null
        setBusy(false)
      }
    },
    [attachPeer, commitActive, qc, teardownPeer],
  )

  const accept = useCallback<CallManager["accept"]>(
    async (id) => {
      const current = activeRef.current
      if (!id || current?.id === id) {
        if (current) await acceptCall(current)
        return
      }
      // Accepting a waiting call ends the current one (one live call at a time).
      const next = waitingRef.current.find((w) => w.id === id)
      if (!next) return
      commitWaiting((prev) => prev.filter((w) => w.id !== id))
      if (current) {
        finishLocal(current, current.answeredAtMs ? "ended" : current.direction === "inbound" ? "rejected" : "missed")
        if (current.id) void callingApi.end(current.id).catch((e) => toast.error(errorMessage(e)))
      }
      setEnded(null)
      commitActive(next)
      await acceptCall(next)
    },
    [acceptCall, commitActive, commitWaiting, finishLocal],
  )

  const answerCall = useCallback<CallManager["answerCall"]>(
    async (call) => {
      if (call.direction !== "inbound" || call.status !== "ringing") {
        toast.error(translate("This call isn't ringing any more"))
        qc.invalidateQueries({ queryKey: ["calls"] })
        return
      }
      // A deliberate tap: take the call in even when the automatic ringing skipped it (ringing over 90 seconds,
      // marked unavailable, or declined here before). The server says whether it can still be answered.
      if (activeRef.current?.id !== call.id && !waitingRef.current.some((w) => w.id === call.id)) {
        doneIdsRef.current.delete(call.id)
        const ringing = fromServer(call)
        if (activeRef.current) commitWaiting((prev) => [...prev, ringing])
        else {
          setEnded(null)
          commitActive(ringing)
        }
      }
      await accept(call.id)
    },
    [accept, commitActive, commitWaiting, qc],
  )

  const decline = useCallback<CallManager["decline"]>(
    async (id) => {
      const target = id ?? activeRef.current?.id
      if (!target) return
      doneIdsRef.current.add(target)
      if (activeRef.current?.id === target) {
        teardownPeer()
        commitActive(null)
      } else {
        commitWaiting((prev) => prev.filter((w) => w.id !== target))
      }
      try {
        await callingApi.end(target)
      } catch (e) {
        toast.error(translate("Couldn't decline the call"), { description: errorMessage(e) })
      }
      qc.invalidateQueries({ queryKey: ["calls"] })
      // Promote the next waiting call into view.
      if (!activeRef.current && waitingRef.current.length) {
        const [next, ...rest] = waitingRef.current
        commitWaiting(() => rest)
        commitActive(next)
      }
    },
    [commitActive, commitWaiting, qc, teardownPeer],
  )

  const hangUp = useCallback<CallManager["hangUp"]>(async () => {
    const current = activeRef.current
    if (!current) return
    if (!current.id) {
      // Still setting up an outgoing call: stop once the setup step in flight returns.
      cancelSetupRef.current = true
      teardownPeer()
      commitActive(null)
      return
    }
    const local = current.answeredAtMs ? "ended" : current.direction === "inbound" ? "rejected" : "missed"
    finishLocal(current, local)
    try {
      const final = await callingApi.end(current.id)
      setEnded((e) => (e && e.call.id === current.id ? { ...e, status: final.status, durationSeconds: final.duration_seconds ?? e.durationSeconds } : e))
    } catch (e) {
      toast.error(translate("Couldn't end the call on WhatsApp"), { description: errorMessage(e) })
    }
    if (!activeRef.current && waitingRef.current.length) {
      const [next, ...rest] = waitingRef.current
      commitWaiting(() => rest)
      commitActive(next)
    }
  }, [commitActive, commitWaiting, finishLocal, teardownPeer])

  const toggleMute = useCallback(() => {
    const next = !muted
    setMuted(next)
    setMicEnabled(peerRef.current, !next && !onHold)
  }, [muted, onHold])

  /** WhatsApp's calling API has no hold action: hold pauses audio both ways locally (mic off, speaker muted). */
  const toggleHold = useCallback(() => {
    const next = !onHold
    setOnHold(next)
    setMicEnabled(peerRef.current, !next && !muted)
  }, [muted, onHold])

  const dismissEnded = useCallback(() => setEnded(null), [])

  // The summary fades after a few seconds.
  useEffect(() => {
    if (!ended) return
    const t = setTimeout(() => setEnded(null), 6000)
    return () => clearTimeout(t)
  }, [ended])

  // Warn before closing the tab mid-call (the browser owns the audio).
  const live = !!active && (active.direction === "outbound" || active.status === "answered")
  useEffect(() => {
    if (!live) return
    const onBeforeUnload = (e: BeforeUnloadEvent) => {
      e.preventDefault()
    }
    window.addEventListener("beforeunload", onBeforeUnload)
    return () => window.removeEventListener("beforeunload", onBeforeUnload)
  }, [live])

  // Release the mic if the provider unmounts (sign-out).
  useEffect(() => () => peerRef.current?.cleanup(), [])

  const value = useMemo<CallManager>(
    () => ({
      active,
      waiting,
      busy,
      ended,
      canAnswer,
      available,
      callSound,
      canCall,
      startCall,
      accept,
      answerCall,
      decline,
      hangUp,
      muted,
      toggleMute,
      onHold,
      toggleHold,
      remoteStream,
      recording,
      connectionState,
      dismissEnded,
    }),
    [active, waiting, busy, ended, canAnswer, available, callSound, canCall, startCall, accept, answerCall, decline, hangUp, muted, toggleMute, onHold, toggleHold, remoteStream, recording, connectionState, dismissEnded],
  )

  return <CallContext.Provider value={value}>{children}</CallContext.Provider>
}
