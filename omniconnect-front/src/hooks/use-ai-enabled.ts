"use client"

import { useQuery } from "@tanstack/react-query"
import { authApi } from "@/api/auth.api"
import { getToken } from "@/lib/auth-token"
import type { ServerFeatures } from "@/types/models"

/**
 * Server capabilities from `/auth/me` (`features`). Shares the app shell's `["me"]`
 * query, so it costs no extra request inside the app.
 */
export function useServerFeatures(): { features: ServerFeatures | undefined; isLoading: boolean } {
  const me = useQuery({ queryKey: ["me"], queryFn: authApi.me, enabled: !!getToken(), staleTime: 5 * 60_000 })
  return { features: me.data?.features, isLoading: me.isLoading }
}

/** True only when the server has an AI provider configured (the AI endpoints return 501 otherwise).
 *  False while loading, so AI actions never flash in and then disappear. */
export function useAiEnabled(): boolean {
  return useServerFeatures().features?.ai_enabled === true
}

/** True when AI image generation is configured on the server. */
export function useAiImageEnabled(): boolean {
  return useServerFeatures().features?.ai_image_enabled === true
}
