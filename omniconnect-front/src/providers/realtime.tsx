"use client"

import { useEffect } from "react"
import { useQueryClient } from "@tanstack/react-query"
import { toast } from "sonner"
import { getEcho, REALTIME_EVENTS, type RealtimeEvent } from "@/lib/echo"
import { useAuthStore } from "@/store/auth-store"

type Handler = (payload: unknown) => void
const listeners = new Map<RealtimeEvent, Set<Handler>>()

/** Subscribe to a realtime event (workspace or own-user channel). Returns an unsubscribe function. */
export function onRealtime(event: RealtimeEvent, fn: Handler) {
  if (!listeners.has(event)) listeners.set(event, new Set())
  listeners.get(event)!.add(fn)
  return () => {
    listeners.get(event)?.delete(fn)
  }
}

/** Joins `private-business.{id}` (ids-only workspace events) and `private-user.{id}` (this member's notifications and
 *  calls, with content) once per session and fans events out to subscribers + react-query invalidation.
 *  No-ops without Reverb config. */
export function RealtimeBridge() {
  const businessId = useAuthStore((s) => s.business?.id)
  const userId = useAuthStore((s) => s.user?.id)
  const qc = useQueryClient()

  useEffect(() => {
    if (!businessId || !userId) return
    const echo = getEcho()
    if (!echo) return
    const channelNames = [`business.${businessId}`, `user.${userId}`]
    for (const channelName of channelNames) {
      const channel = echo.private(channelName)
      for (const event of REALTIME_EVENTS) {
        channel.listen(`.${event}`, (payload: unknown) => {
          // The user channel spans workspaces: keep only the open one's events.
          const from = (payload as { business_id?: string } | null)?.business_id
          if (from && from !== businessId) return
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
              // Only this member's own notifications carry a title; workspace-wide ones are ids only.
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
    }
    return () => {
      for (const channelName of channelNames) echo.leave(channelName)
    }
  }, [businessId, userId, qc])

  return null
}
