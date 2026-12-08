"use client"

import {
  Area, AreaChart, Bar, BarChart, CartesianGrid, Cell, Legend, Pie, PieChart, ResponsiveContainer, Tooltip, XAxis, YAxis,
} from "recharts"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Skeleton } from "@/components/ui/skeleton"
import { EmptyState } from "@/components/shared/states"
import { formatCompact } from "@/lib/utils"

/** Series colours resolve from theme tokens so charts follow light/dark. */
export const SERIES = ["var(--primary)", "var(--accent)", "var(--info)", "var(--warning)", "var(--danger)", "var(--success)"]

export interface SeriesDef {
  key: string
  label: string
  color?: string
}

function ChartTooltip({ active, payload, label }: { active?: boolean; payload?: { name: string; value: number; color: string }[]; label?: string }) {
  if (!active || !payload?.length) return null
  return (
    <div className="rounded-lg border border-border bg-surface px-3 py-2 text-xs shadow-lift">
      <p className="mb-1 font-medium text-fg">{label}</p>
      {payload.map((p) => (
        <p key={p.name} className="flex items-center gap-2 text-muted">
          <span className="size-2 rounded-full" style={{ background: p.color }} />
          {p.name}: <span className="font-medium tabular-nums text-fg">{p.value?.toLocaleString()}</span>
        </p>
      ))}
    </div>
  )
}

const axis = { stroke: "var(--muted-fg)", fontSize: 11, tickLine: false, axisLine: false }

export function ChartCard({
  title,
  description,
  data,
  series,
  xKey = "date",
  kind = "area",
  loading,
  height = 260,
  action,
  className,
}: {
  title: string
  description?: string
  data?: Record<string, unknown>[]
  series: SeriesDef[]
  xKey?: string
  kind?: "area" | "bar" | "pie"
  loading?: boolean
  height?: number
  action?: React.ReactNode
  className?: string
}) {
  const rows = data ?? []
  return (
    <Card className={className}>
      <CardHeader title={title} description={description} action={action} />
      <CardBody>
        {loading ? (
          <Skeleton className="w-full" style={{ height }} />
        ) : rows.length === 0 ? (
          <EmptyState compact title="No data for this period" description="Activity will chart here as it happens." />
        ) : (
          <div style={{ height }}>
            <ResponsiveContainer width="100%" height="100%">
              {kind === "pie" ? (
                <PieChart>
                  <Tooltip content={<ChartTooltip />} />
                  <Pie data={rows} dataKey={series[0].key} nameKey={xKey} innerRadius="58%" outerRadius="85%" paddingAngle={2} strokeWidth={0}>
                    {rows.map((_, i) => (
                      <Cell key={i} fill={SERIES[i % SERIES.length]} />
                    ))}
                  </Pie>
                  <Legend iconType="circle" wrapperStyle={{ fontSize: 12 }} />
                </PieChart>
              ) : kind === "bar" ? (
                <BarChart data={rows} margin={{ left: -16, right: 4, top: 4 }}>
                  <CartesianGrid vertical={false} stroke="var(--border)" strokeDasharray="3 3" />
                  <XAxis dataKey={xKey} {...axis} />
                  <YAxis {...axis} tickFormatter={(v) => formatCompact(Number(v))} />
                  <Tooltip content={<ChartTooltip />} cursor={{ fill: "var(--surface-2)" }} />
                  {series.map((s, i) => (
                    <Bar key={s.key} dataKey={s.key} name={s.label} fill={s.color ?? SERIES[i]} radius={[5, 5, 0, 0]} maxBarSize={28} />
                  ))}
                </BarChart>
              ) : (
                <AreaChart data={rows} margin={{ left: -16, right: 4, top: 4 }}>
                  <defs>
                    {series.map((s, i) => (
                      <linearGradient key={s.key} id={`g-${s.key}`} x1="0" y1="0" x2="0" y2="1">
                        <stop offset="0%" stopColor={s.color ?? SERIES[i]} stopOpacity={0.28} />
                        <stop offset="100%" stopColor={s.color ?? SERIES[i]} stopOpacity={0} />
                      </linearGradient>
                    ))}
                  </defs>
                  <CartesianGrid vertical={false} stroke="var(--border)" strokeDasharray="3 3" />
                  <XAxis dataKey={xKey} {...axis} />
                  <YAxis {...axis} tickFormatter={(v) => formatCompact(Number(v))} />
                  <Tooltip content={<ChartTooltip />} />
                  {series.map((s, i) => (
                    <Area
                      key={s.key}
                      type="monotone"
                      dataKey={s.key}
                      name={s.label}
                      stroke={s.color ?? SERIES[i]}
                      strokeWidth={2}
                      fill={`url(#g-${s.key})`}
                    />
                  ))}
                </AreaChart>
              )}
            </ResponsiveContainer>
          </div>
        )}
      </CardBody>
    </Card>
  )
}
