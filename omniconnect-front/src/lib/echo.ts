"use client"

import Echo from "laravel-echo"
import Pusher from "pusher-js"
import { env } from "@/lib/env"
import { getToken } from "@/lib/auth-token"

/** Reverb (Pusher protocol) client. Returns null when NEXT_PUBLIC_REVERB_APP_KEY
 *  is not configured so every realtime hook quietly no-ops. */
let instance: Echo<"reverb"> | null = null
let failed = false

export function getEcho(): Echo<"reverb"> | null {
  if (typeof window === "undefined" || failed) return null
  if (!env.reverb.key) return null
  if (instance) return instance
  try {
    ;(window as unknown as { Pusher: typeof Pusher }).Pusher = Pusher
    const authBase = env.apiUrl.replace(/\/api\/v1\/?$/, "")
    instance = new Echo({
      broadcaster: "reverb",
      key: env.reverb.key,
      wsHost: env.reverb.host,
      wsPort: env.reverb.port,
      wssPort: env.reverb.port,
      forceTLS: env.reverb.scheme === "https",
      enabledTransports: ["ws", "wss"],
      authEndpoint: `${authBase}/broadcasting/auth`,
      auth: { headers: { Authorization: `Bearer ${getToken() ?? ""}`, Accept: "application/json" } },
    })
    return instance
  } catch {
    failed = true
    return null
  }
}

export function disconnectEcho() {
  instance?.disconnect()
  instance = null
}

export const REALTIME_EVENTS = [
  "conversation.updated",
  "message.created",
  "message.status",
  "notification.created",
  "call.updated",
  "typing",
] as const
export type RealtimeEvent = (typeof REALTIME_EVENTS)[number]
