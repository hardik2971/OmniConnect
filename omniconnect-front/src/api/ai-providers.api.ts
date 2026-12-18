import { http } from "@/lib/http"

export type AiProviderKey = "openai" | "anthropic" | "gemini" | "groq" | "deepseek" | "xai" | "mistral" | "openrouter"

export type AiFeatureKey = "inbox" | "ai_agent" | "voice_bot" | "copilot" | "flows" | "copywriter" | "comment_dm"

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

/** A cap: null = no cap. max_cost is in `currency` (USD). */
export interface AiLimitScope {
  max_tokens: number | null
  max_cost: number | null
}

/** A provider's cap and its prices (USD per million input / output tokens), used to work out cost. */
export interface AiProviderLimit extends AiLimitScope {
  input_price: number | null
  output_price: number | null
}

export interface AiLimits {
  /** Owners and administrators are told once a month when a cap passes this percent. */
  warn_percent: number
  overall: AiLimitScope
  providers: Partial<Record<AiProviderKey, AiProviderLimit>>
}

/** This month's use of the own keys against a cap. */
export interface AiLimitUse {
  tokens_used: number
  /** null when the prices needed to work it out are missing. */
  cost_used: number | null
  max_tokens: number | null
  max_cost: number | null
  /** null when no cap is set. */
  percent: number | null
  state: "ok" | "warning" | "reached"
}

export interface AiLimitsStatus {
  month: string
  currency: string
  limits: AiLimits
  overall: AiLimitUse
  providers: (AiLimitUse & { provider: AiProviderKey; label: string })[]
}

export const aiLimitsApi = {
  get: () => http.get<AiLimitsStatus>("/ai-providers/limits"),
  save: (body: Partial<AiLimits>) => http.put<AiLimitsStatus>("/ai-providers/limits", body),
}
