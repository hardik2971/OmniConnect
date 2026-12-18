"use client"

import { useMemo, useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { AlertTriangle, ArrowDownToLine, ArrowUpFromLine, KeyRound, Plus, RefreshCw, Sparkles, Zap } from "lucide-react"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input, Select } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { Switch } from "@/components/ui/switch"
import { Tabs } from "@/components/ui/tabs"
import { ChartCard } from "@/components/shared/charts"
import { confirm } from "@/components/shared/confirm"
import { PageHeader } from "@/components/shared/page-header"
import { StatCard } from "@/components/shared/stat-card"
import { EmptyState, ErrorState } from "@/components/shared/states"
import {
  aiProvidersApi,
  type AiFeatureKey,
  type AiFeatureOverride,
  type AiProvider,
  type AiProviderKey,
  type AiProvidersOverview,
} from "@/api/ai-providers.api"
import { PlanLock } from "@/components/billing/plan-lock"
import { AiLimitsCard } from "@/components/settings/ai-limits-card"
import { useMutate } from "@/hooks/use-mutate"
import { formatDate, formatNumber } from "@/lib/utils"
import { T, useT } from "@/lib/i18n"

const QK = ["ai-providers"]

const DESCRIPTIONS: Record<AiProviderKey, string> = {
  openai: "GPT models from OpenAI.",
  anthropic: "Claude models from Anthropic.",
  gemini: "Gemini models from Google AI Studio.",
  groq: "Fast answers from open models such as Llama.",
  deepseek: "DeepSeek chat and reasoning models.",
  xai: "Grok models from xAI.",
  mistral: "Mistral and Codestral models.",
  openrouter: "One key for models from many providers.",
}

/** The list to pick from, always containing the current value. */
function withCurrent(models: string[], current?: string | null) {
  return current && !models.includes(current) ? [current, ...models] : models
}

function KeyDialog({ provider, onClose }: { provider: AiProvider | null; onClose: () => void }) {
  const t = useT()
  const [key, setKey] = useState("")
  const [model, setModel] = useState(provider?.default_model ?? "")
  const save = useMutate(() => aiProvidersApi.save(provider!.provider, { api_key: key.trim(), ...(model ? { default_model: model } : {}) }), {
    success: "Key saved",
    invalidate: [QK],
    onSuccess: onClose,
  })
  if (!provider) return null
  return (
    <Dialog
      open={!!provider}
      onClose={onClose}
      title={provider.connected ? t("Replace the {name} key", { name: provider.label }) : t("Add a {name} key", { name: provider.label })}
      description="We check the key with the provider before saving it. It's stored encrypted and only the last 4 characters are shown again."
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button loading={save.isPending} disabled={key.trim().length < 8} onClick={() => save.mutate(undefined)}>
            Save key
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        <Field label="API key" htmlFor="ai-key" required>
          <Input id="ai-key" type="password" autoComplete="off" value={key} onChange={(e) => setKey(e.target.value)} placeholder="Paste the key" />
        </Field>
        {!provider.connected && (
          <Field label="Model" hint="You can change it once the key is saved and the full model list is loaded.">
            <Select value={model} onChange={(e) => setModel(e.target.value)}>
              <option value="">{provider.models[0] ?? t("Default")}</option>
              {provider.models.slice(1).map((m) => (
                <option key={m} value={m}>
                  {m}
                </option>
              ))}
            </Select>
          </Field>
        )}
      </div>
    </Dialog>
  )
}

function ProviderRow({ p, onReplace }: { p: AiProvider; onReplace: () => void }) {
  const t = useT()
  const invalidate = { invalidate: [QK] }
  const update = useMutate((body: { is_enabled?: boolean; default_model?: string }) => aiProvidersApi.save(p.provider, body), { success: "Saved", ...invalidate })
  const test = useMutate(() => aiProvidersApi.test(p.provider), { success: (r) => r.message, ...invalidate })
  const refresh = useMutate(() => aiProvidersApi.models(p.provider, true), { success: "Model list updated", ...invalidate })
  const disconnect = useMutate(() => aiProvidersApi.disconnect(p.provider), { success: "Disconnected", ...invalidate })
  const models = withCurrent(p.models, p.default_model)
  const failing = !!p.last_error || p.last_test_ok === false
  return (
    <div className="flex flex-col gap-3 border-t border-border px-5 py-4 first:border-t-0 lg:flex-row lg:items-center">
      <div className="min-w-0 lg:w-56">
        <p className="font-medium text-fg">{p.label}</p>
        <p className="text-xs text-muted">
          {t("Key {key}", { key: p.key_masked ?? "" })}
          {p.last_tested_at && <> · {t("checked {date}", { date: formatDate(p.last_tested_at, true) })}</>}
        </p>
      </div>
      <div className="flex min-w-0 flex-1 items-center gap-2">
        <Select
          aria-label={t("Model")}
          value={p.default_model ?? ""}
          onChange={(e) => update.mutate({ default_model: e.target.value })}
          className="h-9 min-w-0"
          disabled={update.isPending}
        >
          {models.map((m) => (
            <option key={m} value={m}>
              {m}
            </option>
          ))}
        </Select>
        <Button
          variant="ghost"
          size="icon-sm"
          aria-label="Reload the model list"
          title={p.models_source === "provider" ? t("Reload the model list") : t("Load the model list from the provider")}
          loading={refresh.isPending}
          onClick={() => refresh.mutate(undefined)}
        >
          <RefreshCw />
        </Button>
      </div>
      <div className="flex items-center gap-2 lg:w-40">
        <Switch checked={p.is_enabled} label={t("Use {name}", { name: p.label })} disabled={update.isPending} onCheckedChange={(v) => update.mutate({ is_enabled: v })} />
        {failing ? (
          <Badge tone="danger" dot>
            <T>Needs attention</T>
          </Badge>
        ) : p.is_enabled ? (
          <Badge tone="success" dot>
            <T>On</T>
          </Badge>
        ) : (
          <Badge><T>Off</T></Badge>
        )}
      </div>
      <div className="flex flex-wrap items-center gap-1.5 lg:justify-end">
        <Button variant="outline" size="sm" loading={test.isPending} onClick={() => test.mutate(undefined)}>
          Test key
        </Button>
        <Button variant="ghost" size="sm" onClick={onReplace}>
          Replace key
        </Button>
        <Button
          variant="ghost"
          size="sm"
          className="text-danger"
          loading={disconnect.isPending}
          onClick={async () => {
            if (
              await confirm({
                title: t("Disconnect {name}?", { name: p.label }),
                description: "The key is deleted. Features that used it switch to your default provider, or to the platform's AI.",
                danger: true,
                confirmLabel: "Disconnect",
              })
            )
              disconnect.mutate(undefined)
          }}
        >
          Disconnect
        </Button>
      </div>
      {p.last_error && (
        <p className="flex items-start gap-1.5 rounded-lg bg-danger-soft px-3 py-2 text-xs text-danger lg:basis-full">
          <AlertTriangle className="mt-px size-3.5 shrink-0" />
          <span>
            {p.last_error}
            {p.last_error_at && <span className="text-danger/80"> ({formatDate(p.last_error_at, true)})</span>}
          </span>
        </p>
      )}
    </div>
  )
}

function DefaultsCard({ data }: { data: AiProvidersOverview }) {
  const t = useT()
  const connected = data.providers.filter((p) => p.connected)
  const [defaultProvider, setDefaultProvider] = useState<string>(data.settings.default_provider ?? "")
  const [overrides, setOverrides] = useState<Partial<Record<AiFeatureKey, AiFeatureOverride>>>(data.settings.feature_overrides ?? {})
  const save = useMutate(
    () =>
      aiProvidersApi.updateSettings({
        default_provider: (defaultProvider || null) as AiProviderKey | null,
        feature_overrides: Object.fromEntries(data.features.map((f) => [f.key, overrides[f.key] ?? null])),
      }),
    { success: "AI settings saved", invalidate: [QK] },
  )
  const label = (key: string) => data.providers.find((p) => p.provider === key)?.label ?? key
  const fallback = data.platform_available ? t("Platform AI") : t("No AI (add a key)")
  return (
    <Card>
      <CardHeader
        title="Which AI each feature uses"
        description="Features use the default provider unless you choose another one for them. A provider that's switched off is skipped."
      />
      <CardBody className="space-y-5">
        <Field label="Default provider" hint="Replies made with your own key don't count toward your plan's AI replies. Your provider bills you for them.">
          <Select value={defaultProvider} onChange={(e) => setDefaultProvider(e.target.value)} className="sm:max-w-sm">
            <option value="">{fallback}</option>
            {connected.map((p) => (
              <option key={p.provider} value={p.provider}>
                {p.label}
                {p.is_enabled ? "" : ` (${t("off")})`}
              </option>
            ))}
          </Select>
        </Field>
        {connected.length > 0 && (
          <div className="space-y-2">
            <p className="text-[13px] font-medium text-fg">{t("Per feature")}</p>
            <div className="divide-y divide-border rounded-xl border border-border">
              {data.features.map((f) => {
                const o = overrides[f.key]
                const provider = connected.find((p) => p.provider === o?.provider)
                return (
                  <div key={f.key} className="grid gap-2 px-4 py-3 sm:grid-cols-[1fr_12rem_14rem] sm:items-center">
                    <p className="text-[13.5px] text-fg">{t(f.label)}</p>
                    <Select
                      aria-label={t("Provider for {feature}", { feature: t(f.label) })}
                      value={o?.provider ?? ""}
                      onChange={(e) => {
                        const v = e.target.value as AiProviderKey | ""
                        setOverrides((cur) => {
                          const next = { ...cur }
                          if (v) next[f.key] = { provider: v, model: null }
                          else delete next[f.key]
                          return next
                        })
                      }}
                      className="h-9"
                    >
                      <option value="">{t("Default ({provider})", { provider: defaultProvider ? label(defaultProvider) : fallback })}</option>
                      {connected.map((p) => (
                        <option key={p.provider} value={p.provider}>
                          {p.label}
                        </option>
                      ))}
                    </Select>
                    <Select
                      aria-label={t("Model for {feature}", { feature: t(f.label) })}
                      value={o?.model ?? ""}
                      disabled={!provider}
                      onChange={(e) => setOverrides((cur) => ({ ...cur, [f.key]: { provider: o!.provider, model: e.target.value || null } }))}
                      className="h-9"
                    >
                      <option value="">{provider ? t("Provider's model ({model})", { model: provider.default_model ?? "" }) : t("Default model")}</option>
                      {provider &&
                        withCurrent(provider.models, o?.model).map((m) => (
                          <option key={m} value={m}>
                            {m}
                          </option>
                        ))}
                    </Select>
                  </div>
                )
              })}
            </div>
          </div>
        )}
        <div className="flex justify-end">
          <Button loading={save.isPending} onClick={() => save.mutate(undefined)}>
            Save
          </Button>
        </div>
      </CardBody>
    </Card>
  )
}

function ProvidersTab({ data }: { data: AiProvidersOverview }) {
  const t = useT()
  const [editing, setEditing] = useState<AiProvider | null>(null)
  const connected = data.providers.filter((p) => p.connected)
  const available = data.providers.filter((p) => !p.connected)
  return (
    <div className="space-y-6">
      {!data.platform_available && !connected.some((p) => p.is_enabled) && (
        <p className="flex items-start gap-2 rounded-xl bg-warning-soft px-4 py-3 text-[13px] text-warning">
          <AlertTriangle className="mt-0.5 size-4 shrink-0" />
          {t("AI features are off: this server has no AI of its own. Add a key below to turn them on.")}
        </p>
      )}
      <Card>
        <CardHeader title="Your providers" description="Keys you've added. Turn one off to stop using it without deleting the key." />
        {connected.length ? (
          <div className="mt-3">
            {connected.map((p) => (
              <ProviderRow key={p.provider} p={p} onReplace={() => setEditing(p)} />
            ))}
          </div>
        ) : (
          <CardBody>
            <EmptyState
              compact
              icon={<KeyRound />}
              title="No keys yet"
              description={data.platform_available ? "AI features use the platform's AI until you add a key." : "Add a key to turn on AI features."}
            />
          </CardBody>
        )}
      </Card>
      {connected.length > 0 && <DefaultsCard key={JSON.stringify(data.settings)} data={data} />}
      {connected.length > 0 && <AiLimitsCard connected={connected} />}
      {available.length > 0 && (
        <div>
          <h2 className="mb-3 text-[15px] font-semibold text-fg">{t("Add a provider")}</h2>
          <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            {available.map((p) => (
              <Card key={p.provider} className="flex flex-col p-4">
                <p className="font-medium text-fg">{p.label}</p>
                <p className="mt-1 flex-1 text-[13px] text-muted">{t(DESCRIPTIONS[p.provider])}</p>
                <Button variant="outline" size="sm" className="mt-4" onClick={() => setEditing(p)}>
                  <Plus /> Add key
                </Button>
              </Card>
            ))}
          </div>
        </div>
      )}
      <KeyDialog key={editing?.provider ?? "none"} provider={editing} onClose={() => setEditing(null)} />
    </div>
  )
}

function UsageTab() {
  const t = useT()
  const [month, setMonth] = useState(() => new Date().toISOString().slice(0, 7))
  const q = useQuery({ queryKey: ["ai-providers", "usage", month], queryFn: () => aiProvidersApi.usage(month) })
  const d = q.data
  const days = useMemo(
    () => (d?.by_day ?? []).map((r) => ({ date: r.date.slice(5), input: r.input_tokens, output: r.output_tokens })),
    [d],
  )
  if (q.error) return <ErrorState error={q.error} onRetry={() => q.refetch()} />
  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between gap-3">
        <p className="text-[13px] text-muted">{t("Tokens as reported by each provider, per calendar month (UTC).")}</p>
        <Input type="month" aria-label="Month" value={month} onChange={(e) => e.target.value && setMonth(e.target.value)} className="h-9 w-44" />
      </div>
      <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
        <StatCard label="Input tokens" value={d?.totals.input_tokens} loading={q.isLoading} icon={<ArrowDownToLine />} />
        <StatCard label="Output tokens" value={d?.totals.output_tokens} loading={q.isLoading} icon={<ArrowUpFromLine />} tone="accent" />
        <StatCard label="AI requests" value={d?.totals.calls} loading={q.isLoading} icon={<Zap />} tone="info" hint={d ? t("{n} failed", { n: formatNumber(d.totals.errors) }) : undefined} />
        <StatCard
          label="On your own keys"
          value={d?.totals.own_key.calls}
          loading={q.isLoading}
          icon={<KeyRound />}
          tone="warning"
          hint={d ? t("{n} on the platform's AI", { n: formatNumber(d.totals.platform.calls) }) : undefined}
        />
      </div>
      <ChartCard
        title="Tokens by day"
        data={days}
        loading={q.isLoading}
        kind="bar"
        series={[
          { key: "input", label: t("Input") },
          { key: "output", label: t("Output") },
        ]}
      />
      <div className="grid gap-6 xl:grid-cols-2">
        <UsageTable
          title="By feature"
          loading={q.isLoading}
          rows={(d?.by_feature ?? []).map((r) => ({ key: r.feature, name: r.label, ...r }))}
        />
        <UsageTable
          title="By provider and model"
          loading={q.isLoading}
          rows={(d?.by_model ?? []).map((r) => ({
            key: `${r.provider}-${r.model}-${r.own_key}`,
            name: `${r.provider_label} · ${r.model ?? t("unknown model")}`,
            tag: r.own_key ? "Your key" : "Platform",
            ...r,
          }))}
        />
      </div>
    </div>
  )
}

function UsageTable({
  title,
  rows,
  loading,
}: {
  title: string
  loading: boolean
  rows: { key: string; name: string; tag?: string; calls: number; input_tokens: number; output_tokens: number }[]
}) {
  const t = useT()
  return (
    <Card>
      <CardHeader title={title} />
      <CardBody>
        {loading ? (
          <Skeleton className="h-32 w-full" />
        ) : rows.length === 0 ? (
          <EmptyState compact title="No AI use this month" />
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-[13px]">
              <thead>
                <tr className="text-left text-xs text-muted">
                  <th className="pb-2 font-medium">{t("Name")}</th>
                  <th className="pb-2 text-right font-medium">{t("Requests")}</th>
                  <th className="pb-2 text-right font-medium">{t("Input")}</th>
                  <th className="pb-2 text-right font-medium">{t("Output")}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-border">
                {rows.map((r) => (
                  <tr key={r.key}>
                    <td className="py-2 pr-3">
                      <span className="text-fg">{r.name}</span>
                      {r.tag && (
                        <Badge className="ml-2" tone={r.tag === "Your key" ? "primary" : "neutral"}>
                          {t(r.tag)}
                        </Badge>
                      )}
                    </td>
                    <td className="py-2 text-right tabular-nums">{formatNumber(r.calls)}</td>
                    <td className="py-2 text-right tabular-nums">{formatNumber(r.input_tokens)}</td>
                    <td className="py-2 text-right tabular-nums">{formatNumber(r.output_tokens)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </CardBody>
    </Card>
  )
}

export function AiProvidersView() {
  const t = useT()
  const [tab, setTab] = useState<"providers" | "usage">("providers")
  const q = useQuery({ queryKey: QK, queryFn: aiProvidersApi.overview })
  return (
    <>
      <PageHeader
        title="AI providers"
        description="Use your own AI keys for the inbox, AI agents, voice bots, copilot and more. Without a key, AI features use the platform's AI."
      />
      <PlanLock feature="own_ai_keys" title="Your plan doesn't include your own AI keys" description="Keys you added stay, but adding or replacing a key needs a plan with your own AI keys." />
      <Tabs
        className="mb-6"
        value={tab}
        onChange={setTab}
        items={[
          { value: "providers", label: "Providers" },
          { value: "usage", label: "Token usage" },
        ]}
      />
      {tab === "usage" ? (
        <UsageTab />
      ) : q.error ? (
        <ErrorState error={q.error} onRetry={() => q.refetch()} />
      ) : !q.data ? (
        <div className="space-y-4">
          <Skeleton className="h-40 w-full" />
          <Skeleton className="h-40 w-full" />
        </div>
      ) : (
        <ProvidersTab data={q.data} />
      )}
      <p className="mt-8 flex items-center gap-1.5 text-xs text-muted">
        <Sparkles className="size-3.5" /> {t("If your key fails, the feature shows why and stops. It never switches to the platform's AI on its own.")}
      </p>
    </>
  )
}
