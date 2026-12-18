"use client"

import { useState } from "react"
import Link from "next/link"
import { useRouter } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { Bot, Camera, Heart, MessageCircle, MessagesSquare, MoreHorizontal, Pencil, Plus, RefreshCw, Send, Sparkles, Trash2, Workflow } from "lucide-react"
import { commentAutomationsApi, type CommentActivity, type CommentChannelState, type CommentRule } from "@/api/comment-automations.api"
import { Badge, type Tone } from "@/components/ui/badge"
import { Button, buttonClass } from "@/components/ui/button"
import { Card } from "@/components/ui/card"
import { Select } from "@/components/ui/input"
import { Menu } from "@/components/ui/menu"
import { Switch } from "@/components/ui/switch"
import { Tabs } from "@/components/ui/tabs"
import { AutomationsNav } from "@/components/automations/automations-nav"
import { MetaAccountCard } from "@/components/connectors/meta-account"
import { confirm } from "@/components/shared/confirm"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { PlanLock } from "@/components/billing/plan-lock"
import { StatCard } from "@/components/shared/stat-card"
import { useDebounce } from "@/hooks/use-debounce"
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import { T, useT } from "@/lib/i18n"
import { canAccess } from "@/lib/rbac"
import { useRoles } from "@/store/auth-store"
import { formatDate } from "@/lib/utils"

export function PlatformIcon({ platform }: { platform: "facebook" | "instagram" | "both" }) {
  const t = useT()
  if (platform === "instagram") return <Camera className="size-4 shrink-0 text-muted" aria-label="Instagram" />
  if (platform === "both") return <MessagesSquare className="size-4 shrink-0 text-muted" aria-label={t("Facebook and Instagram")} />
  return (
    <span className="w-4 shrink-0 text-center font-display font-bold text-muted" role="img" aria-label="Facebook">
      f
    </span>
  )
}

const CHANNEL_LABEL = { facebook: "Facebook", instagram: "Instagram", both: "Facebook and Instagram" } as const

const STATE: Record<CommentChannelState["state"], { tone: Tone; label: string }> = {
  ready: { tone: "success", label: "Answering comments" },
  reconnect: { tone: "warning", label: "Needs permission" },
  not_linked: { tone: "neutral", label: "Comments off" },
  error: { tone: "danger", label: "Last reply failed" },
}

const ACTIVITY: Record<CommentActivity["status"], { tone: Tone; label: string }> = {
  done: { tone: "success", label: "Answered" },
  partial: { tone: "warning", label: "Partly answered" },
  failed: { tone: "danger", label: "Failed" },
  no_match: { tone: "neutral", label: "No rule matched" },
  skipped: { tone: "info", label: "Skipped" },
}

function ChannelsCard({ channels }: { channels: CommentChannelState[] }) {
  const t = useT()
  const isAdmin = canAccess(useRoles(), "settings") // connecting and signing in to Facebook again is administrator-only
  const link = useMutate((id: string) => commentAutomationsApi.link(id), { success: "Comments turned on", invalidate: [["comment-automations"]] })
  if (!channels.length) {
    return (
      <Card className="mb-6 flex flex-col gap-3 p-4 sm:flex-row sm:items-center">
        <p className="min-w-0 flex-1 text-sm text-muted">
          <T>Connect a Facebook Page or Instagram account in Settings, Channels to answer its comments.</T>
        </p>
        {isAdmin ? (
          <Link href="/settings/channels" className={buttonClass("outline")}>
            <T>Connect a channel</T>
          </Link>
        ) : (
          <p className="text-xs text-muted">
            <T>Ask an administrator to connect one.</T>
          </p>
        )}
      </Card>
    )
  }
  return (
    <Card className="mb-6 divide-y divide-border">
      {channels.map((c) => (
        <div key={c.id} className="flex flex-col gap-2 p-4 sm:flex-row sm:items-center">
          <div className="flex min-w-0 flex-1 items-center gap-2.5">
            <PlatformIcon platform={c.platform} />
            <div className="min-w-0">
              <p className="truncate text-sm font-medium">
                {c.name}
                {c.username && <span className="ml-1.5 font-normal text-muted">@{c.username}</span>}
              </p>
              {c.state === "reconnect" && !isAdmin && <p className="text-xs text-muted">{t("Ask an administrator to sign in to Facebook again in Settings, Channels.")}</p>}
              {c.state === "reconnect" && isAdmin && (
                <p className="text-xs text-muted">
                  {c.missing_permissions?.length
                    ? t("Sign in to Facebook again and allow: {list}. Then turn comments on.", { list: c.missing_permissions.join(", ") })
                    : t("Facebook did not allow comments for this Page. Sign in to Facebook again, allow every permission, then turn comments on.")}
                </p>
              )}
              {c.state === "not_linked" && <p className="text-xs text-muted">{t("Connected before Comment to DM existed. Turn comments on once.")}</p>}
              {c.state === "error" && c.error && <p className="text-xs text-danger">{t(c.error)}</p>}
              {!c.enabled && <p className="text-xs text-muted">{t("This channel is switched off, so comments are not answered.")}</p>}
            </div>
          </div>
          <Badge tone={STATE[c.state].tone} dot>
            {t(STATE[c.state].label)}
          </Badge>
          {c.state !== "ready" && (c.state !== "reconnect" || isAdmin) && (
            <Button size="sm" variant="outline" loading={link.isPending && link.variables === c.id} disabled={link.isPending} onClick={() => link.mutate(c.id)}>
              <RefreshCw /> {t(c.state === "error" ? "Check again" : "Turn comments on")}
            </Button>
          )}
        </div>
      ))}
    </Card>
  )
}

function RuleActions({ r }: { r: CommentRule }) {
  const t = useT()
  const items: [boolean, React.ReactNode, string][] = [
    [r.like_comment && r.channel !== "instagram", <Heart key="l" className="size-4" />, "Likes the comment"],
    [r.public_reply, <MessageCircle key="r" className="size-4" />, "Replies in public"],
    [r.send_dm, <Send key="d" className="size-4" />, "Sends a private message"],
    [r.follow_up === "flow", <Workflow key="f" className="size-4" />, "Starts a chatbot flow"],
    [r.follow_up === "ai_agent", <Bot key="a" className="size-4" />, "Hands over to an AI agent"],
  ]
  return (
    <span className="flex items-center gap-1.5 text-muted">
      {items
        .filter(([on]) => on)
        .map(([, icon, label]) => (
          <span key={label} title={t(label)} aria-label={t(label)} className="rounded-md bg-surface-2 p-1">
            {icon}
          </span>
        ))}
    </span>
  )
}

function Trigger({ r }: { r: CommentRule }) {
  const t = useT()
  if (r.trigger_type === "any") return <span className="text-muted">{t("Any comment")}</span>
  if (r.trigger_type === "ai_intent")
    return (
      <span className="inline-flex max-w-xs items-center gap-1.5 text-sm text-accent" title={r.intent ?? ""}>
        <Sparkles className="size-3.5 shrink-0" /> <span className="truncate">{r.intent}</span>
      </span>
    )
  return (
    <span className="flex flex-wrap items-center gap-1">
      {r.keywords.slice(0, 3).map((k) => (
        <Badge key={k}>{k}</Badge>
      ))}
      {r.keywords.length > 3 && <span className="text-xs text-muted">{t("+{n} more", { n: r.keywords.length - 3 })}</span>}
      {r.match_type === "exact" && <span className="text-xs text-muted">{t("whole comment")}</span>}
    </span>
  )
}

function RulesTable() {
  const router = useRouter()
  const t = useT()
  const [search, setSearch] = useState("")
  const [channel, setChannel] = useState("")
  const [status, setStatus] = useState("")
  const q = useDebounce(search, 300)
  const rules = useQuery({ queryKey: ["comment-automations", "rules", q, channel, status], queryFn: () => commentAutomationsApi.list({ search: q || undefined, channel: channel || undefined, status: status || undefined }) })
  const toggle = useMutate((r: CommentRule) => commentAutomationsApi.update(r.id, { is_active: !r.is_active }), {
    success: (r) => (r.is_active ? "Rule switched on" : "Rule paused"),
    invalidate: [["comment-automations"]],
  })
  const remove = useMutate((id: string) => commentAutomationsApi.remove(id), { success: "Rule deleted", invalidate: [["comment-automations"]] })
  const filtered = !!(q || channel || status)
  return (
    <DataTable<CommentRule>
      rows={rules.data ?? []}
      rowKey={(r) => r.id}
      loading={rules.isLoading}
      fetching={rules.isFetching}
      error={rules.error}
      onRetry={() => rules.refetch()}
      search={search}
      onSearch={setSearch}
      searchPlaceholder="Search by name or keyword"
      toolbar={
        <>
          <Select aria-label={t("Channel")} className="h-9 w-40" value={channel} onChange={(e) => setChannel(e.target.value)}>
            <option value="">All channels</option>
            <option value="facebook">Facebook</option>
            <option value="instagram">Instagram</option>
          </Select>
          <Select aria-label={t("Status")} className="h-9 w-36" value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="">Any status</option>
            <option value="active">On</option>
            <option value="paused">Paused</option>
          </Select>
        </>
      }
      empty={{
        title: filtered ? "No rules match" : "No rules yet",
        description: filtered ? undefined : "Answer comments on your posts automatically and move the conversation to a private message.",
        action: filtered ? undefined : (
          <Link href="/automations/comments/edit" className={buttonClass()}>
            <Plus /> <T>New rule</T>
          </Link>
        ),
      }}
      columns={[
        {
          key: "name",
          header: "Rule",
          cell: (r) => (
            <div className="flex min-w-0 items-center gap-2.5">
              <PlatformIcon platform={r.channel} />
              <div className="min-w-0">
                <Link href={`/automations/comments/edit?id=${r.id}`} className="block truncate font-medium hover:underline">
                  {r.name}
                </Link>
                <span className="block truncate text-xs text-muted">{r.connection ? r.connection.name : t(CHANNEL_LABEL[r.channel])}</span>
              </div>
            </div>
          ),
        },
        {
          key: "posts",
          header: "Posts",
          hideOnMobile: true,
          cell: (r) => <span className="text-muted">{r.post_scope === "all" ? t("All posts") : t("{n} chosen", { n: r.posts.length })}</span>,
        },
        { key: "trigger", header: "When", hideOnMobile: true, cell: (r) => <Trigger r={r} /> },
        { key: "actions_set", header: "Does", hideOnMobile: true, cell: (r) => <RuleActions r={r} /> },
        {
          key: "stats",
          header: "Results",
          cell: (r) => (
            <div className="text-sm">
              <p className="font-display font-semibold">{t("{n} messages", { n: r.stats.dms_sent })}</p>
              <p className="text-xs text-muted">
                {t("{n} comments", { n: r.stats.hits })}
                {r.stats.dms_failed + r.stats.replies_failed > 0 && <span className="text-danger"> · {t("{n} failed", { n: r.stats.dms_failed + r.stats.replies_failed })}</span>}
              </p>
            </div>
          ),
        },
        {
          key: "is_active",
          header: "On",
          cell: (r) => <Switch checked={r.is_active} disabled={toggle.isPending} onCheckedChange={() => toggle.mutate(r)} label={t("Switch {name} on or off", { name: r.name })} />,
        },
        {
          key: "menu",
          header: <span className="sr-only"><T>Actions</T></span>,
          className: "text-right",
          cell: (r) => (
            <Menu
              portal
              trigger={(m) => (
                <Button variant="ghost" size="icon-sm" aria-label="Actions" {...m}>
                  <MoreHorizontal />
                </Button>
              )}
              items={[
                { label: "Edit", icon: <Pencil />, onSelect: () => router.push(`/automations/comments/edit?id=${r.id}`) },
                {
                  label: "Delete",
                  icon: <Trash2 />,
                  danger: true,
                  onSelect: async () => {
                    if (await confirm({ title: "Delete this rule?", description: "Comments are no longer answered by it. Its activity stays in the list.", danger: true, confirmLabel: "Delete" })) remove.mutate(r.id)
                  },
                },
              ]}
            />
          ),
        },
      ]}
    />
  )
}

function ActivityTable() {
  const t = useT()
  const [status, setStatus] = useState("")
  const list = useList<CommentActivity>(["comment-automations", "activity"], (p) => commentAutomationsApi.activity(p), { filters: { status: status || undefined } })
  const result = (label: string, a?: { status: string; error?: string }) =>
    a && (
      <li className={a.status === "failed" ? "text-danger" : "text-muted"}>
        {t(label)}: {a.status === "failed" ? t(a.error ?? "Failed") : t("done")}
      </li>
    )
  return (
    <DataTable<CommentActivity>
      rows={list.items}
      rowKey={(e) => e.id}
      loading={list.isLoading}
      fetching={list.isFetching}
      error={list.error}
      onRetry={() => list.refetch()}
      pagination={list.pagination}
      onPageChange={list.setPage}
      toolbar={
        <Select aria-label={t("Result")} className="h-9 w-44" value={status} onChange={(e) => setStatus(e.target.value)}>
          <option value="">Every comment</option>
          {Object.entries(ACTIVITY).map(([k, v]) => (
            <option key={k} value={k}>
              {v.label}
            </option>
          ))}
        </Select>
      }
      empty={{ title: "No comments yet", description: "Comments on your posts show here once a rule is switched on." }}
      columns={[
        {
          key: "comment",
          header: "Comment",
          cell: (e) => (
            <div className="flex min-w-0 items-start gap-2.5">
              <PlatformIcon platform={e.platform} />
              <div className="min-w-0">
                <p className="text-sm font-medium">{e.author_name ?? t("Someone")}</p>
                <p className="line-clamp-2 max-w-md break-words text-sm text-muted">{e.text}</p>
              </div>
            </div>
          ),
        },
        { key: "rule", header: "Rule", hideOnMobile: true, cell: (e) => <span className="text-sm">{e.rule?.name ?? <span className="text-muted">—</span>}</span> },
        {
          key: "result",
          header: "Result",
          cell: (e) => (
            <div className="space-y-1">
              <Badge tone={ACTIVITY[e.status].tone}>{t(ACTIVITY[e.status].label)}</Badge>
              {e.note && <p className="max-w-xs text-xs text-muted">{t(e.note)}</p>}
              <ul className="text-xs">
                {result("Like", e.actions.like)}
                {result("Public reply", e.actions.public_reply)}
                {result("Private message", e.actions.dm)}
              </ul>
              {e.follow_up_status && <p className="text-xs text-muted">{t(e.follow_up_status === "pending" ? "Follow-up starts when they answer" : e.follow_up_status === "started" ? "Follow-up started" : "Follow-up could not start")}</p>}
            </div>
          ),
        },
        {
          key: "when",
          header: "When",
          hideOnMobile: true,
          cell: (e) => (
            <div className="text-sm text-muted">
              {formatDate(e.created_at, true)}
              {e.conversation_id && (
                <Link href={`/inbox?c=${e.conversation_id}`} className="block text-primary hover:underline">
                  <T>Open chat</T>
                </Link>
              )}
            </div>
          ),
        },
      ]}
    />
  )
}

export function CommentDmView() {
  const t = useT()
  const [tab, setTab] = useState<"rules" | "activity">("rules")
  const overview = useQuery({ queryKey: ["comment-automations", "overview"], queryFn: commentAutomationsApi.overview })
  const d = overview.data
  return (
    <>
      <PageHeader
        title="Comment to DM"
        description="Answer comments on your Facebook and Instagram posts, then carry on in a private message."
        actions={
          <Link href="/automations/comments/edit" className={buttonClass()}>
            <Plus /> <T>New rule</T>
          </Link>
        }
      />
      <AutomationsNav />
      <div className="mt-6" />
      <PlanLock feature="comment_to_dm" title="Your plan doesn't include Comment to DM" description="Your rules are kept, but new ones and changes need a plan with Comment to DM." />
      <MetaAccountCard why="Needed to read and answer comments on your Pages and Instagram accounts." />
      {d && <ChannelsCard channels={d.channels} />}
      <div className="mb-6 grid grid-cols-2 gap-4 xl:grid-cols-4">
        <StatCard label="Rules switched on" value={d?.totals.active} loading={overview.isLoading} icon={<Workflow />} hint={d ? t("{n} rules in all", { n: d.totals.rules }) : undefined} />
        <StatCard label="Comments seen" value={d?.totals.comments} loading={overview.isLoading} icon={<MessageCircle />} tone="info" />
        <StatCard label="Comments answered" value={d?.totals.answered} loading={overview.isLoading} icon={<Heart />} tone="accent" />
        <StatCard label="Private messages sent" value={d?.totals.dms_sent} loading={overview.isLoading} icon={<Send />} tone="primary" />
      </div>
      <Tabs
        className="mb-4"
        value={tab}
        onChange={setTab}
        items={[
          { value: "rules", label: "Rules", count: d?.totals.rules },
          { value: "activity", label: "Activity" },
        ]}
      />
      {tab === "rules" ? <RulesTable /> : <ActivityTable />}
    </>
  )
}
