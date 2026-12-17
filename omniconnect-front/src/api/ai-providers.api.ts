import { http } from "@/lib/http"

export type AiProviderKey = "openai" | "anthropic" | "gemini" | "groq" | "deepseek" | "xai" | "mistral" | "openrouter"

export type AiFeatureKey = "inbox" | "ai_agent" | "voice_bot" | "copilot" | "flows" | "copywriter"

export interface AiProvider {
  provider: AiProviderKey
  label: string
  connected: boolean
  is_enabled: boolean
  /** "••••abcd": the key itself is never returned. */
  key_masked: string | null
  default_model: string | null
  models: string[]
  /** provider = read from the provider with the workspace's key; suggested = our short list. */
  models_source: "provider" | "suggested"
  last_tested_at: string | null
  last_test_ok: boolean | null
  last_error: string | null
  last_error_at: string | null
}

export interface AiFeatureOverride {
  provider: AiProviderKey
  model: string | null
}

export interface AiProviderSettings {
  /** null = the platform's AI. */
  default_provider: AiProviderKey | null
  feature_overrides: Partial<Record<AiFeatureKey, AiFeatureOverride>>
}

export interface AiProvidersOverview {
  providers: AiProvider[]
  settings: AiProviderSettings
  features: { key: AiFeatureKey; label: string }[]
  /** The server has its own AI key the workspace can fall back to. */
  platform_available: boolean
}

export interface AiUsageFigures {
  calls: number
  errors: number
  input_tokens: number
  output_tokens: number
}

export interface AiUsageReport {
  month: string
  totals: AiUsageFigures & { own_key: AiUsageFigures; platform: AiUsageFigures }
  by_day: (AiUsageFigures & { date: string })[]
  by_feature: (AiUsageFigures & { feature: string; label: string })[]
  by_model: (AiUsageFigures & { provider: string; provider_label: string; model: string | null; own_key: boolean })[]
}

export interface AiProviderBody {
  api_key?: string
  default_model?: string | null
  is_enabled?: boolean
}

export const aiProvidersApi = {
  overview: () => http.get<AiProvidersOverview>("/ai-providers"),
  save: (provider: AiProviderKey, body: AiProviderBody) => http.put<AiProvider>(`/ai-providers/${provider}`, body),
  test: (provider: AiProviderKey) => http.post<{ ok: boolean; message: string; provider: AiProvider }>(`/ai-providers/${provider}/test`),
  models: (provider: AiProviderKey, refresh = false) =>
    http.get<{ models: string[]; source: "provider" | "suggested" }>(`/ai-providers/${provider}/models`, refresh ? { refresh: 1 } : undefined),
  disconnect: (provider: AiProviderKey) => http.delete(`/ai-providers/${provider}`),
  updateSettings: (body: { default_provider?: AiProviderKey | null; feature_overrides?: Partial<Record<AiFeatureKey, AiFeatureOverride | null>> }) =>
    http.put<AiProviderSettings>("/ai-providers/settings", body),
  usage: (month?: string) => http.get<AiUsageReport>("/ai-providers/usage", month ? { month } : undefined),
}
