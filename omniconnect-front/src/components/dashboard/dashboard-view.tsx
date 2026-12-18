"use client"

import { useState } from "react"
import Link from "next/link"
import { useQuery } from "@tanstack/react-query"
import { AnimatePresence, motion } from "framer-motion"
import { ArrowDownLeft, ArrowUpRight, Bot, CalendarDays, CheckCheck, Clock, Inbox, Megaphone, MessageCircleReply, MessagesSquare, Plus, RefreshCw, Send, Users } from "lucide-react"
import { dashboardApi } from "@/api/dashboard.api"
import { PageHeader } from "@/components/shared/page-header"
import { pctChange, StatCard } from "@/components/shared/stat-card"
import { ChartCard } from "@/components/shared/charts"
import { DateRange, type RangeKey } from "@/components/shared/date-range"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { AnimatedCounter } from "@/components/shared/animated-counter"
import { Stagger, StaggerItem } from "@/components/shared/motion"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Avatar } from "@/components/ui/avatar"
import { StatusBadge } from "@/components/ui/badge"
import { Progress } from "@/components/ui/progress"
import { Skeleton, SkeletonRows } from "@/components/ui/skeleton"
import { Button, buttonClass } from "@/components/ui/button"
import { FunnelBars } from "@/components/campaigns/campaign-stats"
import { activityText } from "@/lib/activity"
import { T, useT } from "@/lib/i18n"
import { cn, formatDuration, formatNumber, formatPercent, timeAgo } from "@/lib/utils"
import { appointmentsApi } from "@/api/crm.api"
import { useWorkspaceZone } from "@/hooks/use-workspace-zone"
import { canAccess } from "@/lib/rbac"
import { dateIn, formatDay, formatTimeIn } from "@/lib/zoned"
import { useAuthStore, useRoles } from "@/store/auth-store"

function greeting() {
  const h = new Date().getHours()
  return h < 12 ? "Good morning" : h < 18 ? "Good afternoon" : "Good evening"
}

/** The one loud element on the page: a live view of the inbox right now. */
function LivePulse({ open, unassigned, bot, loading }: { open?: number; unassigned?: number; bot?: number; loading: boolean }) {
  return (
    <div className="lagoon-pattern relative overflow-hidden rounded-[var(--radius-xl)] p-6 text-white shadow-float">
      <div className="flex items-center gap-2 text-[13px] text-lagoon-fg/80">
        <span className="relative flex size-2.5">
          <span className="absolute inline-flex size-full animate-pulse-ring rounded-full bg-primary" />
          <span className="relative inline-flex size-2.5 rounded-full bg-primary" />
        </span>
        <T>Live in your inbox</T>
      </div>
      <div className="mt-4 flex flex-wrap items-end gap-x-10 gap-y-4">
        <div>
          <div className="font-display text-[56px] font-semibold leading-none tracking-tight tabular-nums">
            {loading ? <Skeleton className="h-14 w-28 opacity-30" /> : <AnimatedCounter value={open ?? 0} />}
          </div>
          <p className="mt-1 text-sm text-lagoon-fg/75"><T>open conversations</T></p>
        </div>
        <div className="flex gap-8 pb-1">
          <div>
            <p className="font-display text-2xl font-semibold tabular-nums">{loading ? "–" : <AnimatedCounter value={unassigned ?? 0} />}</p>
            <p className="text-xs text-lagoon-fg/70"><T>waiting for an agent</T></p>
          </div>
          <div>
            <p className="font-display text-2xl font-semibold tabular-nums">{loading ? "–" : <AnimatedCounter value={bot ?? 0} />}</p>
            <p className="text-xs text-lagoon-fg/70"><T>handled by chatbots</T></p>
          </div>
        </div>
      </div>
      <Link
        href="/inbox"
        className="mt-6 inline-flex items-center gap-2 rounded-[10px] bg-white px-4 py-2 text-sm font-semibold text-lagoon transition-transform hover:-translate-y-0.5 active:scale-[0.98]"
      >
        <Inbox className="size-4" /> <T>Open team inbox</T>
      </Link>
      {/* drifting bubbles */}
      <div aria-hidden className="pointer-events-none absolute -right-6 top-6 hidden w-56 space-y-2 md:block">
        {[0, 1, 2].map((i) => (
          <motion.div
            key={i}
            className={cn("h-8 rounded-2xl", i % 2 ? "ml-10 bg-primary/40" : "bg-white/10")}
            initial={{ opacity: 0, x: 30 }}
            animate={{ opacity: [0, 1, 1, 0], x: [30, 0, 0, -10] }}
            transition={{ duration: 6, repeat: Infinity, delay: i * 1.6, times: [0, 0.15, 0.8, 1] }}
          />
        ))}
      </div>
    </div>
  )
}

export function DashboardView() {
  const user = useAuthStore((s) => s.user)
  const t = useT()
  const [range, setRange] = useState<RangeKey>("7d")
  const q = useQuery({ queryKey: ["dashboard", range], queryFn: () => dashboardApi.overview({ range }) })
  const d = q.data
  const loading = q.isLoading
  const days = range === "7d" ? 7 : range === "30d" ? 30 : 90
  const funnel = d?.campaign_funnel
  const automated = d?.conversations_in_range ? ((d.automated_conversations ?? 0) / d.conversations_in_range) * 100 : 0
  const showBookings = canAccess(useRoles(), "crm")

  return (
    <>
      <PageHeader
        title={`${t(greeting())}${user?.name ? `, ${user.name.split(" ")[0]}` : ""}`}
        description="Here's how your WhatsApp channel is doing."
        actions={
          <>
            <DateRange value={range} onChange={setRange} />
            <Button variant="outline" size="icon" aria-label="Refresh" loading={q.isFetching && !loading} onClick={() => void q.refetch()}>
              {(!q.isFetching || loading) && <RefreshCw />}
            </Button>
            <Link href="/campaigns/new" className={buttonClass("primary", "md")}>
              <Plus /> <T>New campaign</T>
            </Link>
          </>
        }
      />

      {q.error ? (
        <Card>
          <ErrorState error={q.error} onRetry={() => q.refetch()} />
        </Card>
      ) : (
        <div className="space-y-6">
          <div className="grid grid-cols-1 gap-6 xl:grid-cols-[1.25fr_1fr]">
            <LivePulse open={d?.open_conversations} unassigned={d?.unassigned_conversations} bot={d?.bot_conversations} loading={loading} />
            <Stagger className="grid grid-cols-2 gap-4">
              <StaggerItem>
                <StatCard
                  label="Contacts"
                  icon={<Users />}
                  value={d?.total_contacts}
                  loading={loading}
                  delta={pctChange(d?.contacts_added_this_month, d?.contacts_added_last_month)}
                  hint={d?.contacts_added_last_24_hours ? `+${d.contacts_added_last_24_hours} today` : "vs last month"}
                />
              </StaggerItem>
              <StaggerItem>
                <StatCard
                  label="Messages sent"
                  icon={<Send />}
                  tone="accent"
                  value={d?.messages_sent_this_week ?? d?.messages_sent}
                  loading={loading}
                  delta={pctChange(d?.messages_sent_this_week, d?.messages_sent_last_week)}
                  hint="vs last week"
                />
              </StaggerItem>
              <StaggerItem>
                <StatCard
                  label="Response rate"
                  icon={<MessageCircleReply />}
                  tone="info"
                  value={d?.response_rate}
                  format={(n) => formatPercent(n)}
                  loading={loading}
                  delta={d?.response_rate !== undefined && d?.response_rate_last_week !== undefined ? d.response_rate - d.response_rate_last_week : null}
                  hint="pts vs last week"
                />
              </StaggerItem>
              <StaggerItem>
                <StatCard
                  label="Avg. first reply"
                  icon={<Clock />}
                  tone="warning"
                  value={d?.average_response_time_seconds}
                  format={(n) => formatDuration(n)}
                  loading={loading}
                  hint={t(d?.live_campaigns === 1 ? "{n} live campaign" : "{n} live campaigns", { n: d?.live_campaigns ?? 0 })}
                />
              </StaggerItem>
            </Stagger>
          </div>

          <Stagger className="grid grid-cols-2 gap-4 xl:grid-cols-4">
            <StaggerItem>
              <StatCard label="Conversations" icon={<MessagesSquare />} value={d?.conversations_in_range} loading={loading} hint={t("Last {days} days", { days })} />
            </StaggerItem>
            <StaggerItem>
              <StatCard
                label="Automated"
                icon={<Bot />}
                tone="accent"
                value={automated}
                format={(n) => formatPercent(n)}
                loading={loading}
                hint={t(d?.automated_conversations === 1 ? "{n} chat with a bot or AI reply" : "{n} chats with a bot or AI reply", { n: formatNumber(d?.automated_conversations ?? 0) })}
              />
            </StaggerItem>
            <StaggerItem>
              <StatCard label="Solved" icon={<CheckCheck />} tone="info" value={d?.resolved_in_range} loading={loading} hint={t("Last {days} days", { days })} />
            </StaggerItem>
            <StaggerItem>
              <StatCard
                label="Delivered"
                icon={<Send />}
                value={d?.messages_in_range?.delivered}
                loading={loading}
                hint={t("of {sent} sent, {failed} failed", { sent: formatNumber(d?.messages_in_range?.sent ?? 0), failed: formatNumber(d?.messages_in_range?.failed ?? 0) })}
              />
            </StaggerItem>
          </Stagger>

          <div className="grid grid-cols-1 gap-6 xl:grid-cols-[minmax(0,1.6fr)_minmax(0,1fr)]">
            <ChartCard
              title="Conversations"
              description={t("Chats customers wrote in each day, last {days} days", { days })}
              data={d?.conversations_by_day}
              loading={loading}
              kind="bar"
              series={[
                { key: "total", label: t("All") },
                { key: "automated", label: t("With a bot or AI reply") },
              ]}
            />
            <Card>
              <CardHeader title="Campaign results" description={t("All campaigns, last {days} days", { days })} />
              <CardBody>
                {loading ? (
                  <SkeletonRows rows={4} />
                ) : !funnel?.sent ? (
                  <EmptyState compact icon={<Megaphone />} title="No campaign messages" description="Nothing went out in this period." />
                ) : (
                  <FunnelBars
                    total={funnel.sent}
                    stages={[
                      { label: t("Sent"), value: funnel.sent, color: "bg-primary/60" },
                      { label: t("Delivered"), value: funnel.delivered, color: "bg-primary" },
                      { label: t("Read"), value: funnel.opened, color: "bg-info" },
                      { label: t("Replied"), value: funnel.replied, color: "bg-accent" },
                    ]}
                  />
                )}
              </CardBody>
            </Card>
          </div>

          <div className="grid grid-cols-1 gap-6 xl:grid-cols-[minmax(0,1.6fr)_minmax(0,1fr)]">
            <ChartCard
              title="Message volume"
              description={t("Sent and received each day, last {days} days", { days })}
              data={d?.messages_by_day}
              loading={loading}
              series={[
                { key: "sent", label: t("Sent") },
                { key: "received", label: t("Received") },
              ]}
            />
            <Card>
              <CardHeader
                title="Latest activity"
                action={
                  <Link href="/inbox" className="text-[13px] font-medium text-primary hover:underline"><T>Inbox</T></Link>
                }
              />
              <CardBody className="pt-3">
                {loading ? (
                  <SkeletonRows rows={5} />
                ) : !d?.recent_messages?.length ? (
                  <EmptyState compact title="No messages yet" description="Conversations will show up here as customers write in." />
                ) : (
                  <ul className="-mx-2">
                    <AnimatePresence initial>
                      {d.recent_messages.slice(0, 6).map((m, i) => (
                        <motion.li key={m.id} initial={{ opacity: 0, x: 12 }} animate={{ opacity: 1, x: 0 }} transition={{ delay: i * 0.06 }}>
                          <Link href={`/inbox?c=${m.conversation_id}`} className="flex items-center gap-3 rounded-lg px-2 py-2 hover:bg-surface-2">
                            <Avatar name={m.contact_name} size={34} />
                            <span className="min-w-0 flex-1">
                              <span className="block truncate text-sm font-medium">{m.contact_name || m.contact_phone}</span>
                              <span className="block truncate text-xs text-muted">
                                {activityText(m.text ?? null) || (m.type && m.type !== "text" ? `${m.type[0].toUpperCase()}${m.type.slice(1)} message` : m.direction === "inbound" ? "Sent you a message" : "You replied")}
                              </span>
                            </span>
                            <span className="flex flex-col items-end gap-1">
                              {m.direction === "inbound" ? <ArrowDownLeft className="size-3.5 text-primary" /> : <ArrowUpRight className="size-3.5 text-accent" />}
                              <span className="text-[11px] text-muted">{timeAgo(m.created_at)}</span>
                            </span>
                          </Link>
                        </motion.li>
                      ))}
                    </AnimatePresence>
                  </ul>
                )}
              </CardBody>
            </Card>
          </div>

          <div className={cn("grid grid-cols-1 gap-6", showBookings && "xl:grid-cols-[minmax(0,1.6fr)_minmax(0,1fr)]")}>
            <Card>
              <CardHeader
                title="Campaign performance"
                description="Your most recent broadcasts"
                action={
                  <Link href="/campaigns" className="text-[13px] font-medium text-primary hover:underline"><T>All campaigns</T></Link>
                }
              />
              <CardBody>
                {loading ? (
                  <SkeletonRows rows={3} />
                ) : !d?.campaigns?.length ? (
                  <EmptyState
                    compact
                    icon={<Megaphone />}
                    title="No campaigns yet"
                    description="Send an approved template to a segment to start a conversation at scale."
                    action={
                      <Link href="/campaigns/new" className={buttonClass("primary", "sm")}>
                        <T>Create a campaign</T>
                      </Link>
                    }
                  />
                ) : (
                  <div className="divide-y divide-border">
                    {d.campaigns.map((c) => (
                      <Link key={c.id} href={`/campaigns/details?id=${c.id}`} className="grid grid-cols-1 items-center gap-3 py-3 sm:grid-cols-[1.4fr_1fr_repeat(3,90px)]">
                        <span className="min-w-0">
                          <span className="block truncate font-medium">{c.name}</span>
                          <StatusBadge status={c.status} className="mt-1" />
                        </span>
                        <Progress value={c.progress_percent ?? 0} />
                        <Metric label="Sent" value={c.sent} />
                        <Metric label="Opened" value={c.open_rate} pct />
                        <Metric label="Replied" value={c.reply_rate} pct />
                      </Link>
                    ))}
                  </div>
                )}
              </CardBody>
            </Card>
            {showBookings && <UpcomingBookings />}
          </div>

          <QuickStart />
        </div>
      )}
    </>
  )
}

/** The next few scheduled appointments, soonest first. */
function UpcomingBookings() {
  const t = useT()
  const zone = useWorkspaceZone()
  const today = dateIn(new Date(), zone)
  const q = useQuery({
    queryKey: ["appointments", "upcoming", today],
    // Today's list starts at midnight; drop the ones already over.
    queryFn: async () => (await appointmentsApi.list({ from: today, status: "scheduled", order: "asc", per_page: 10 })).items.filter((a) => new Date(a.ends_at).getTime() > Date.now()).slice(0, 5),
  })
  const rows = q.data ?? []
  return (
    <Card>
      <CardHeader
        title="Upcoming bookings"
        description="The next appointments on your calendar"
        action={
          <Link href="/calendar" className="text-[13px] font-medium text-primary hover:underline"><T>Calendar</T></Link>
        }
      />
      <CardBody className="pt-3">
        {q.isLoading ? (
          <SkeletonRows rows={4} />
        ) : q.error ? (
          <ErrorState error={q.error} onRetry={() => q.refetch()} />
        ) : !rows.length ? (
          <EmptyState compact icon={<CalendarDays />} title="Nothing booked" description="New appointments will show up here." />
        ) : (
          <ul className="-mx-2">
            {rows.map((a) => (
              <li key={a.id}>
                <Link href="/calendar" className="flex items-center gap-3 rounded-lg px-2 py-2 hover:bg-surface-2">
                  <Avatar name={a.contact_name ?? undefined} size={34} />
                  <span className="min-w-0 flex-1">
                    <span className="block truncate text-sm font-medium">{a.contact_name ?? t("Deleted contact")}</span>
                    <span className="block truncate text-xs text-muted">{[a.service_name, a.staff_name].filter(Boolean).join(" · ") || a.contact_phone}</span>
                  </span>
                  <span className="text-right text-xs">
                    <span className="block font-medium">{formatDay(dateIn(a.starts_at, zone), { weekday: "short", month: "short", day: "numeric" })}</span>
                    <span className="block tabular-nums text-muted">{formatTimeIn(a.starts_at, zone)}</span>
                  </span>
                </Link>
              </li>
            ))}
          </ul>
        )}
      </CardBody>
    </Card>
  )
}

function Metric({ label, value, pct }: { label: string; value?: number; pct?: boolean }) {
  const t = useT()
  return (
    <span className="text-sm">
      <span className="block font-display font-semibold tabular-nums">{pct ? formatPercent(value ?? 0) : (value ?? 0).toLocaleString()}</span>
      <span className="text-xs text-muted">{t(label)}</span>
    </span>
  )
}

function QuickStart() {
  const t = useT()
  const items = [
    { href: "/contacts/import", icon: Users, title: "Import contacts", body: "Bring in a CSV and tag people as they land." },
    { href: "/campaigns/templates/new", icon: Megaphone, title: "Write a template", body: "Get a message approved by Meta for broadcasts." },
    { href: "/automations/chatbots", icon: Bot, title: "Build a chatbot", body: "Answer the common questions without an agent." },
  ]
  return (
    <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
      {items.map((i) => (
        <Link
          key={i.href}
          href={i.href}
          className="group flex gap-3 rounded-[var(--radius-lg)] border border-dashed border-border p-4 transition-colors hover:border-primary/50 hover:bg-primary-soft/30"
        >
          <span className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-surface-2 text-primary transition-transform group-hover:scale-110">
            <i.icon className="size-4" />
          </span>
          <span>
            <span className="block text-sm font-semibold">{t(i.title)}</span>
            <span className="block text-[13px] text-muted">{t(i.body)}</span>
          </span>
        </Link>
      ))}
    </div>
  )
}
