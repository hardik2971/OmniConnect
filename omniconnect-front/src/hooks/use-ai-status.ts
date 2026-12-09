"use client"

import { ApiError } from "@/lib/http"
import { useServerFeatures } from "@/hooks/use-ai-enabled"

export const AI_NOT_CONFIGURED = "AI isn't set up on this workspace yet. Ask your administrator to connect an AI provider."

/** True when the API answered "this AI feature isn't configured" (501 / 503). */
export function isAiUnavailable(err: unknown) {
  return err instanceof ApiError && (err.status === 501 || err.status === 503)
}

/**
 * Which AI features the server can run, from the `features` flags on `/auth/me` (the same source as
 * useAiEnabled). AI actions read this to hide themselves or show an "AI not configured" state
 * instead of a raw 501. While loading, `ready` is false.
 */
export function useAiStatus() {
  const { features, isLoading } = useServerFeatures()
  return {
    ready: !isLoading && !!features,
    /** Text features: copywriter, compliance, flow generator, agent, suggest reply, summaries. */
    configured: features?.ai_enabled === true,
    imageConfigured: features?.ai_image_enabled === true,
  }
}
