"use client"

import { useEffect } from "react"
import { useQueryClient } from "@tanstack/react-query"
import { toast } from "sonner"
import { getEcho, REALTIME_EVENTS, type RealtimeEvent } from "@/lib/echo"
import { useAuthStore } from "@/store/auth-store"

type Handler = (payload: unknown) => void
const listeners = new Map<RealtimeEvent, Set<Handler>>()

/** Subscribe to a business-channel event. Returns an unsubscribe function. */
export function onRealtime(event: RealtimeEvent, fn: Handler) {
  if (!listeners.has(event)) listeners.set(event, new Set())
  listeners.get(event)!.add(fn)
  return () => {
    listeners.get(event)?.delete(fn)
  }
}

/** Joins `private-business.{id}` once per session and fans events out to
 *  subscribers + react-query invalidation. No-ops without Reverb config. */
export function RealtimeBridge() {
  const businessId = useAuthStore((s) => s.business?.id)
  const qc = useQueryClient()

  useEffect(() => {
    if (!businessId) return
    const echo = getEcho()
    if (!echo) return
    const channelName = `business.${businessId}`
    const channel = echo.private(channelName)
    for (const event of REALTIME_EVENTS) {
      channel.listen(`.${event}`, (payload: unknown) => {
        listeners.get(event)?.forEach((fn) => fn(payload))
        switch (event) {
          case "conversation.updated":
            qc.invalidateQueries({ queryKey: ["conversations"] })
            qc.invalidateQueries({ queryKey: ["conversation"] })
            qc.invalidateQueries({ queryKey: ["inbox-summary"] })
            break
          case "message.created":
            qc.invalidateQueries({ queryKey: ["conversations"] })
            break
          case "notification.created": {
            qc.invalidateQueries({ queryKey: ["notifications"] })
            const p = payload as { title?: string; body?: string }
            if (p?.title) toast(p.title, { description: p.body })
            break
          }
          case "call.updated":
            qc.invalidateQueries({ queryKey: ["calls"] })
            break
        }
      })
    }
    return () => {
      echo.leave(channelName)
    }
  }, [businessId, qc])

  return null
}
