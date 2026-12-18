"use client"

import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { ShieldCheck } from "lucide-react"
import { aiLimitsApi, type AiLimitUse, type AiLimitsStatus, type AiProvider, type AiProviderKey } from "@/api/ai-providers.api"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Field, Input } from "@/components/ui/input"
import { Progress } from "@/components/ui/progress"
import { Skeleton } from "@/components/ui/skeleton"
import { ErrorState } from "@/components/shared/states"
import { useMutate } from "@/hooks/use-mutate"
import { ApiError } from "@/lib/http"
import { T, useT } from "@/lib/i18n"
import { formatCurrency, formatNumber } from "@/lib/utils"

const QK = ["ai-providers", "limits"]

type Num = string
interface ProviderForm {
  max_tokens: Num
  max_cost: Num
  input_price: Num
  output_price: Num
}

const str = (v: number | null | undefined): Num => (v === null || v === undefined ? "" : String(v))
const num = (v: Num): number | null => (v.trim() === "" ? null : Number(v))

function UseRow({ name, use, currency }: { name: string; use: AiLimitUse; currency: string }) {
  const t = useT()
  const capped = use.percent !== null
  return (
    <div className="space-y-1.5 px-4 py-3">
      <div className="flex items-center justify-between gap-3 text-[13px]">
        <span className="font-medium text-fg">{name}</span>
        {use.state === "reached" ? (
          <Badge tone="danger" dot>
            {t("Limit reached")}
          </Badge>
        ) : use.state === "warning" ? (
          <Badge tone="warning" dot>
            {t("{n}% used", { n: use.percent ?? 0 })}
          </Badge>
        ) : capped ? (
          <Badge tone="success">{t("{n}% used", { n: use.percent ?? 0 })}</Badge>
        ) : (
          <Badge>{t("No limit")}</Badge>
        )}
      </div>
      {capped && <Progress value={use.percent ?? 0} tone={use.state === "reached" ? "danger" : use.state === "warning" ? "warning" : "primary"} />}
      <p className="text-xs text-muted">
        {use.max_tokens !== null
          ? t("{used} of {max} tokens", { used: formatNumber(use.tokens_used), max: formatNumber(use.max_tokens) })
          : t("{used} tokens", { used: formatNumber(use.tokens_used) })}
        {use.cost_used !== null &&
          " · " +
            (use.max_cost !== null
              ? t("{used} of {max}", { used: formatCurrency(use.cost_used, currency), max: formatCurrency(use.max_cost, currency) })
              : formatCurrency(use.cost_used, currency))}
      </p>
    </div>
  )
}

function LimitsForm({ status, connected }: { status: AiLimitsStatus; connected: AiProvider[] }) {
  const t = useT()
  const l = status.limits
  const [warn, setWarn] = useState(str(l.warn_percent))
  const [overall, setOverall] = useState({ max_tokens: str(l.overall.max_tokens), max_cost: str(l.overall.max_cost) })
  const [providers, setProviders] = useState<Partial<Record<AiProviderKey, ProviderForm>>>(() =>
    Object.fromEntries(
      connected.map((p) => {
        const c = l.providers[p.provider]
        return [p.provider, { max_tokens: str(c?.max_tokens), max_cost: str(c?.max_cost), input_price: str(c?.input_price), output_price: str(c?.output_price) }]
      }),
    ),
  )
  const save = useMutate(
    () =>
      aiLimitsApi.save({
        warn_percent: num(warn) ?? 80,
        overall: { max_tokens: num(overall.max_tokens), max_cost: num(overall.max_cost) },
        providers: Object.fromEntries(
          Object.entries(providers).map(([k, v]) => [k, { max_tokens: num(v.max_tokens), max_cost: num(v.max_cost), input_price: num(v.input_price), output_price: num(v.output_price) }]),
        ),
      }),
    { success: "Limits saved", invalidate: [QK] },
  )
  const errors = save.error instanceof ApiError ? (save.error.errors ?? {}) : {}
  const err = (k: string) => errors[k]?.[0]
  const setP = (p: AiProviderKey, patch: Partial<ProviderForm>) => setProviders((cur) => ({ ...cur, [p]: { ...cur[p]!, ...patch } }))
  const currency = status.currency

  return (
    <div className="space-y-5">
      <div className="grid gap-4 sm:grid-cols-3">
        <Field label="Monthly tokens, all keys" htmlFor="lim-tokens" error={err("overall.max_tokens")} hint="Input and output tokens together. Empty means no limit.">
          <Input id="lim-tokens" type="number" min={1} inputMode="numeric" value={overall.max_tokens} onChange={(e) => setOverall((o) => ({ ...o, max_tokens: e.target.value }))} />
        </Field>
        <Field label={t("Monthly cost, all keys ({currency})", { currency })} htmlFor="lim-cost" error={err("overall.max_cost")} hint="Needs the prices of every provider below.">
          <Input id="lim-cost" type="number" min={0.01} step="0.01" value={overall.max_cost} onChange={(e) => setOverall((o) => ({ ...o, max_cost: e.target.value }))} />
        </Field>
        <Field label="Warn at (%)" htmlFor="lim-warn" error={err("warn_percent")} hint="Owners and administrators get a notice once a month.">
          <Input id="lim-warn" type="number" min={10} max={99} value={warn} onChange={(e) => setWarn(e.target.value)} />
        </Field>
      </div>
      {connected.length > 0 && (
        <div className="space-y-2">
          <p className="text-[13px] font-medium text-fg">
            <T>Per provider</T>
          </p>
          <p className="text-xs text-muted">
            {t("Prices are what your provider charges, in {currency} per million tokens. They're only used to work out cost here.", { currency })}
          </p>
          <div className="divide-y divide-border rounded-xl border border-border">
            {connected.map((p) => {
              const v = providers[p.provider]
              if (!v) return null
              const k = `providers.${p.provider}`
              return (
                <div key={p.provider} className="grid gap-3 px-4 py-3 sm:grid-cols-[10rem_repeat(4,minmax(0,1fr))] sm:items-start">
                  <p className="pt-1.5 text-[13.5px] font-medium text-fg">{p.label}</p>
                  <Field label="Monthly tokens" error={err(`${k}.max_tokens`)}>
                    <Input type="number" min={1} aria-label={t("Monthly tokens for {name}", { name: p.label })} value={v.max_tokens} onChange={(e) => setP(p.provider, { max_tokens: e.target.value })} />
                  </Field>
                  <Field label={t("Monthly cost ({currency})", { currency })} error={err(`${k}.max_cost`)}>
                    <Input type="number" min={0.01} step="0.01" aria-label={t("Monthly cost for {name}", { name: p.label })} value={v.max_cost} onChange={(e) => setP(p.provider, { max_cost: e.target.value })} />
                  </Field>
                  <Field label="Input price" error={err(`${k}.input_price`)}>
                    <Input type="number" min={0} step="0.0001" aria-label={t("Input price for {name}", { name: p.label })} value={v.input_price} onChange={(e) => setP(p.provider, { input_price: e.target.value })} />
                  </Field>
                  <Field label="Output price" error={err(`${k}.output_price`)}>
                    <Input type="number" min={0} step="0.0001" aria-label={t("Output price for {name}", { name: p.label })} value={v.output_price} onChange={(e) => setP(p.provider, { output_price: e.target.value })} />
                  </Field>
                </div>
              )
            })}
          </div>
        </div>
      )}
      <div className="flex justify-end">
        <Button loading={save.isPending} onClick={() => save.mutate(undefined)}>
          <T>Save limits</T>
        </Button>
      </div>
    </div>
  )
}

/** Settings → AI providers: monthly caps on the workspace's own keys, a warning level and this month's use (administrators). */
export function AiLimitsCard({ connected }: { connected: AiProvider[] }) {
  const t = useT()
  const q = useQuery({ queryKey: QK, queryFn: aiLimitsApi.get })
  const d = q.data
  return (
    <Card>
      <CardHeader
        title={
          <span className="flex items-center gap-2">
            <ShieldCheck className="size-4 text-primary" />
            {t("Safeguards and limits")}
          </span>
        }
        description="Cap what your own keys can use each month (UTC). At 100% AI features on those keys stop with a clear message and nothing is sent to the provider. The platform's AI isn't counted here: your plan's AI replies cap it."
      />
      <CardBody className="space-y-6">
        {q.error ? (
          <ErrorState error={q.error} onRetry={() => q.refetch()} />
        ) : !d ? (
          <Skeleton className="h-40 w-full" />
        ) : (
          <>
            <div className="divide-y divide-border rounded-xl border border-border">
              <UseRow name={t("All your keys")} use={d.overall} currency={d.currency} />
              {d.providers.map((p) => (
                <UseRow key={p.provider} name={p.label} use={p} currency={d.currency} />
              ))}
            </div>
            <LimitsForm key={JSON.stringify(d.limits) + connected.map((p) => p.provider).join()} status={d} connected={connected} />
          </>
        )}
      </CardBody>
    </Card>
  )
}
