/**
 * WebRTC plumbing for WhatsApp Business Calling (ported from the reference implementation).
 *
 *  - Incoming: Meta's SDP offer arrives with the call (webhook → API → `call.updated` / GET call). We apply it,
 *    create an answer, wait for ICE gathering and POST the full SDP to /calling/calls/{id}/answer.
 *  - Outgoing: we create the offer, wait for ICE gathering and POST it to /calling/initiate. Meta's answer SDP
 *    arrives later through the `connect` webhook and is applied with setRemoteDescription.
 *
 * Meta's calling API does not support trickle ICE: candidates must be baked into the SDP we send, hence the
 * gathering wait. STUN finds the agent's public address; TURN (NEXT_PUBLIC_TURN_*) is needed behind strict NATs.
 * Meta's calling stack speaks Opus, which every browser offers by default.
 */

import { translate } from "@/lib/i18n"

const DEFAULT_STUN: RTCIceServer = { urls: ["stun:stun.l.google.com:19302"] }

/** How long to wait for ICE gathering before sending whatever candidates we have. */
export const ICE_GATHERING_TIMEOUT_MS = 4000

export function hasTurnConfigured(): boolean {
  return !!(process.env.NEXT_PUBLIC_TURN_URL && process.env.NEXT_PUBLIC_TURN_USERNAME && process.env.NEXT_PUBLIC_TURN_PASSWORD)
}

/** ICE servers from env; falls back to Google's public STUN. */
export function getIceServers(): RTCIceServer[] {
  const servers: RTCIceServer[] = []
  const url = process.env.NEXT_PUBLIC_TURN_URL
  const username = process.env.NEXT_PUBLIC_TURN_USERNAME
  const credential = process.env.NEXT_PUBLIC_TURN_PASSWORD
  if (url && username && credential) servers.push({ urls: url, username, credential })
  servers.push(DEFAULT_STUN)
  return servers
}

export interface PeerSession {
  pc: RTCPeerConnection
  localStream: MediaStream
  remoteStream: MediaStream
  cleanup: () => void
}

// ─── Microphone ──────────────────────────────────────────────────────────────

/** `other`: not a mic-access problem (codec, SDP, ICE), so don't blame the mic. */
export type MicFailureReason = "denied" | "unavailable" | "busy" | "insecure" | "other"

export function isMediaCaptureAvailable(): boolean {
  return typeof navigator !== "undefined" && typeof navigator.mediaDevices?.getUserMedia === "function"
}

/** `navigator.mediaDevices` only exists in a secure context (https or localhost). */
export function assertMediaCaptureAvailable(): void {
  if (isMediaCaptureAvailable()) return
  throw new DOMException("Microphone access needs a secure connection (https), so calls don't work over plain http.", "NotSupportedError")
}

function errorName(error: unknown): string {
  if (typeof DOMException !== "undefined" && error instanceof DOMException) return error.name
  if (error && typeof error === "object" && "name" in error) return String((error as { name: unknown }).name)
  return ""
}

export function classifyMicError(error: unknown): MicFailureReason {
  switch (errorName(error)) {
    case "NotAllowedError":
    case "PermissionDeniedError":
    case "SecurityError":
      return "denied"
    case "NotFoundError":
    case "DevicesNotFoundError":
      return "unavailable"
    case "NotSupportedError":
      return "insecure"
    case "NotReadableError":
    case "TrackStartError":
      return "busy"
    default:
      return "other"
  }
}

/** Agent-facing explanation for a call setup failure (names the mic only when it is at fault). */
export function describeCallSetupError(error: unknown): { title: string; description: string } {
  switch (classifyMicError(error)) {
    case "denied":
      return {
        title: translate("Microphone blocked"),
        description: translate("Allow microphone access for this site in your browser's address bar, then try again."),
      }
    case "unavailable":
      return { title: translate("No microphone found"), description: translate("Connect a microphone or headset, then try again.") }
    case "insecure":
      return { title: translate("Calls need a secure connection"), description: translate("Open OmniConnect over https to use the microphone.") }
    case "busy":
      return { title: translate("Microphone is busy"), description: translate("Another app is using your microphone. Close it and try again.") }
    default:
      return { title: translate("Couldn't set up the call"), description: error instanceof Error ? error.message : String(error) }
  }
}

// ─── Peer connection ─────────────────────────────────────────────────────────

/**
 * Captures the agent's mic and builds a peer connection with it attached. `onRemoteStream` gets a FRESH
 * MediaStream every time a remote track lands: `MediaStream.addTrack()` fires no event for programmatic adds and
 * keeps the same reference, so a React consumer would otherwise keep playing an empty stream (one-way audio).
 */
export async function createPeerSession(onRemoteStream?: (stream: MediaStream) => void): Promise<PeerSession> {
  assertMediaCaptureAvailable()
  const localStream = await navigator.mediaDevices.getUserMedia({
    audio: { echoCancellation: true, noiseSuppression: true, autoGainControl: true },
    video: false,
  })

  const pc = new RTCPeerConnection({ iceServers: getIceServers() })
  for (const track of localStream.getTracks()) pc.addTrack(track, localStream)

  pc.addEventListener("iceconnectionstatechange", () => log("iceConnectionState →", pc.iceConnectionState))
  pc.addEventListener("connectionstatechange", () => log("connectionState →", pc.connectionState))
  pc.addEventListener("icecandidateerror", (e) => warn("ICE candidate error", e))

  const remoteStream = new MediaStream()
  pc.addEventListener("track", (event) => {
    log("remote track received", { kind: event.track.kind })
    remoteStream.addTrack(event.track)
    onRemoteStream?.(new MediaStream(remoteStream.getTracks()))
  })

  const cleanup = () => {
    for (const t of localStream.getTracks()) t.stop()
    for (const t of remoteStream.getTracks()) t.stop()
    pc.close()
  }

  return { pc, localStream, remoteStream, cleanup }
}

/** Toggle the local mic without dropping the peer connection. */
export function setMicEnabled(session: PeerSession | null, enabled: boolean): void {
  if (!session) return
  for (const t of session.localStream.getAudioTracks()) t.enabled = enabled
}

/** Wait until ICE gathering completes (or the timeout passes, then send partial candidates). */
export async function waitForIceGatheringComplete(pc: RTCPeerConnection, timeoutMs = ICE_GATHERING_TIMEOUT_MS): Promise<void> {
  if (pc.iceGatheringState === "complete") return
  await new Promise<void>((resolve) => {
    let done = false
    const finish = () => {
      if (done) return
      done = true
      pc.removeEventListener("icegatheringstatechange", onChange)
      clearTimeout(timer)
      resolve()
    }
    const onChange = () => {
      if (pc.iceGatheringState === "complete") finish()
    }
    const timer = setTimeout(() => {
      warn("ICE gathering timed out; sending partial candidates", { state: pc.iceGatheringState })
      finish()
    }, timeoutMs)
    pc.addEventListener("icegatheringstatechange", onChange)
  })
}

/** Outgoing: create offer → wait for ICE → final SDP with candidates (what Meta `connect` needs). */
export async function createOfferAndGatherIce(pc: RTCPeerConnection): Promise<string> {
  const offer = await pc.createOffer({ offerToReceiveAudio: true })
  await pc.setLocalDescription(offer)
  log("local offer set", { codecs: extractAudioCodecs(offer.sdp ?? "") })
  await waitForIceGatheringComplete(pc)
  return pc.localDescription?.sdp ?? offer.sdp ?? ""
}

/** Incoming: apply Meta's offer → create answer → wait for ICE → final SDP (what Meta `accept` needs). */
export async function answerOfferAndGatherIce(pc: RTCPeerConnection, offerSdp: string): Promise<string> {
  log("applying remote offer", { codecs: extractAudioCodecs(offerSdp) })
  await pc.setRemoteDescription({ type: "offer", sdp: offerSdp })
  const answer = await pc.createAnswer()
  await pc.setLocalDescription(answer)
  log("local answer set", { codecs: extractAudioCodecs(answer.sdp ?? "") })
  await waitForIceGatheringComplete(pc)
  return pc.localDescription?.sdp ?? answer.sdp ?? ""
}

/** Outgoing: apply Meta's answer from the `connect` webhook. */
export async function applyRemoteAnswer(pc: RTCPeerConnection, sdp: string): Promise<void> {
  if (pc.signalingState !== "have-local-offer") return // already applied (realtime + polling can both deliver it)
  log("applying remote answer", { codecs: extractAudioCodecs(sdp) })
  await pc.setRemoteDescription({ type: "answer", sdp })
}

/** Audio codecs in an SDP: handy for spotting Opus mismatches with Meta. */
function extractAudioCodecs(sdp: string): string[] {
  const codecs: string[] = []
  for (const line of sdp.split(/\r?\n/)) {
    const m = line.match(/^a=rtpmap:\d+\s+([^/]+)\//)
    if (m) codecs.push(m[1])
  }
  return codecs
}

function log(...args: unknown[]): void {
  if (process.env.NODE_ENV !== "production") console.log("[call]", ...args)
}
function warn(...args: unknown[]): void {
  console.warn("[call]", ...args)
}
