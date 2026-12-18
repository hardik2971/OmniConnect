"use client"

import { useState } from "react"
import Link from "next/link"
import { useRouter } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { BookCheck, CheckCheck, Download, Eye, Gauge, MoreHorizontal, Plus, Send, Trash2, XCircle } from "lucide-react"
import { toast } from "sonner"
import { campaignsApi } from "@/api/campaigns.api"
import { Button, buttonClass } from "@/components/ui/button"
import { Card, CardBody } from "@/components/ui/card"
import { Menu } from "@/components/ui/menu"
import { Progress } from "@/components/ui/progress"
import { StatusBadge } from "@/components/ui/badge"
import { Tabs } from "@/components/ui/tabs"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { StatCard } from "@/components/shared/stat-card"
import { Stagger, StaggerItem } from "@/components/shared/motion"
import { confirm } from "@/components/shared/confirm"
import { CampaignsNav } from "@/components/campaigns/campaigns-nav"
import { CampaignStatusBadge, MiniProgress, audienceLabel } from "@/components/campaigns/campaign-stats"
import { channelMeta } from "@/components/campaigns/campaign-channels"
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import { errorMessage } from "@/lib/http"
import { T, useT } from "@/lib/i18n"
import { downloadBlob, formatDate, formatNumber, formatPercent, humanize } from "@/lib/utils"
import type { Campaign } from "@/types/models"

/** `Campaign::STATUSES` values the tabs filter on. */
type StatusTab = "" | "draft" | "scheduled" | "sending" | "sent" | "failed"

export function CampaignsView({ scheduledOnly = false }: { scheduledOnly?: boolean }) {
  const router = useRouter()
  const t = useT()
  const [status, setStatus] = useState<StatusTab>(scheduledOnly ? "scheduled" : "")
  const [exporting, setExporting] = useState(false)
  const list = useList<Campaign>(["campaigns"], (p) => campaignsApi.list(p), { filters: { status: status || undefined } })
  const stats = useQuery({ queryKey: ["campaigns", "stats"], queryFn: () => campaignsApi.stats(), enabled: !scheduledOnly })
  const limits = useQuery({ queryKey: ["campaigns", "limits"], queryFn: campaignsApi.limits })

  const inv = [["campaigns"]]
  const sendNow = useMutate((id: string) => campaignsApi.sendNow(id), { success: "Campaign is sending", invalidate: inv })
  const cancel = useMutate((id: string) => campaignsApi.unschedule(id), { success: "Schedule cleared, campaign moved to drafts", invalidate: inv })
  const remove = useMutate((id: string) => campaignsApi.remove(id), { success: "Campaign deleted", invalidate: inv })

  const exportCsv = async () => {
    setExporting(true)
    try {
      downloadBlob(await campaignsApi.export({ status: status || undefined }), "campaigns.csv")
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setExporting(false)
    }
  }

  const s = stats.data?.counters
  const deliveryRate = s && s.sent ? (s.delivered / s.sent) * 100 : s ? 0 : undefined
  const readRate = s && s.sent ? (s.read / s.sent) * 100 : s ? 0 : undefined
  const l = limits.data
  const daily = l?.daily_limit
  const usedPct = daily?.limit ? ((daily.used ?? 0) / daily.limit) * 100 : 0
  const quality = l?.messaging_quality?.rating

  return (
    <>
      <PageHeader
        title={scheduledOnly ? "Scheduled campaigns" : "Campaigns"}
        description={scheduledOnly ? "Broadcasts waiting for their send time." : "Broadcast approved templates to the right audience, then watch them land."}
        actions={
          <>
            <Button variant="outline" loading={exporting} onClick={exportCsv}>
              <Download /> Export
            </Button>
            <Link href="/campaigns/new" className={buttonClass("primary")}>
              <Plus /> <T>New campaign</T>
            </Link>
          </>
        }
      >
        <CampaignsNav />
      </PageHeader>

      {!scheduledOnly && (
        <div className="mb-6 grid grid-cols-1 gap-4 lg:grid-cols-[1fr_300px]">
          <Stagger className="grid grid-cols-2 gap-4 md:grid-cols-4">
            <StaggerItem>
              <StatCard label="Messages sent" icon={<Send />} value={s?.sent} loading={stats.isLoading} />
            </StaggerItem>
            <StaggerItem>
              <StatCard label="Delivery rate" icon={<CheckCheck />} value={deliveryRate} format={(n) => formatPercent(n)} loading={stats.isLoading} tone="info" />
            </StaggerItem>
            <StaggerItem>
              <StatCard label="Read rate" icon={<BookCheck />} value={readRate} format={(n) => formatPercent(n)} loading={stats.isLoading} tone="accent" />
            </StaggerItem>
            <StaggerItem>
              <StatCard label="Failed" icon={<XCircle />} value={s?.failed} loading={stats.isLoading} tone="danger" />
            </StaggerItem>
          </Stagger>
          <Card>
            <CardBody className="space-y-3">
              <div className="flex items-center justify-between">
                <p className="flex items-center gap-2 text-sm font-medium">
                  <Gauge className="size-4 text-primary" /> <T>Daily sending limit</T>
                </p>
                {quality && <StatusBadge status={quality} />}
              </div>
              <p className="font-display text-2xl font-semibold tabular-nums">
                {formatNumber(daily?.used ?? 0)}{" "}
                <span className="text-base font-normal text-muted">/ {daily ? (daily.limit === null ? t("Unlimited") : formatNumber(daily.limit)) : "—"}</span>
              </p>
              <Progress value={usedPct} tone={usedPct > 85 ? "warning" : "primary"} />
              <p className="text-xs text-muted">
                {daily?.tier ? `${t("Meta messaging tier: {tier}.", { tier: t(humanize(daily.tier)) })} ` : ""}{t("Unique contacts you can start conversations with today.")}
              </p>
            </CardBody>
          </Card>
        </div>
      )}

      {!scheduledOnly && (
        <Tabs<StatusTab>
          className="mb-4"
          value={status}
          onChange={(v) => {
            setStatus(v)
            list.setPage(1)
          }}
          items={[
            { value: "", label: "All" },
            { value: "draft", label: "Drafts" },
            { value: "scheduled", label: "Scheduled" },
            { value: "sending", label: "Sending" },
            { value: "sent", label: "Completed" },
            { value: "failed", label: "Failed" },
          ]}
        />
      )}

      <DataTable<Campaign>
        rows={list.items}
        rowKey={(r) => r.id}
        loading={list.isLoading}
        fetching={list.isFetching}
        error={list.error}
        onRetry={() => list.refetch()}
        pagination={list.pagination}
        onPageChange={list.setPage}
        search={list.search}
        onSearch={list.setSearch}
        searchPlaceholder="Search campaigns"
        sort={list.sort}
        onSortChange={list.setSort}
        onRowClick={(r) => router.push(`/campaigns/details?id=${r.id}`)}
        empty={{
          title: scheduledOnly ? "Nothing scheduled" : "No campaigns yet",
          description: scheduledOnly ? "Pick “Schedule for later” in the campaign builder to queue a broadcast." : "Send an approved template to a segment and track delivery, reads and replies.",
          action: (
            <Link href="/campaigns/new" className={buttonClass("primary", "sm")}>
              <Plus /> <T>Create a campaign</T>
            </Link>
          ),
        }}
        columns={[
          {
            key: "name",
            header: "Campaign",
            sortable: true,
            cell: (r) => (
              <span>
                <span className="block font-medium">{r.name || t("Untitled campaign")}</span>
                <span className="text-xs text-muted">{r.message_template?.name ?? t("No template")}</span>
              </span>
            ),
          },
          { key: "status", header: "Status", cell: (r) => <CampaignStatusBadge status={r.status} /> },
          {
            key: "channel",
            header: "Channel",
            hideOnMobile: true,
            cell: (r) => {
              const first = r.channels?.[0]
              const { icon: Icon, label } = channelMeta(first?.channel ?? "whatsapp")
              const more = (r.channels?.length ?? 1) - 1
              return (
                <span className="flex items-center gap-1.5 text-[13px]">
                  <Icon className="size-3.5 text-muted" />
                  <span className="max-w-[160px] truncate">{first?.name ?? label}</span>
                  {more > 0 && <span className="text-xs text-muted">{more > 1 ? t("+{count} fallbacks", { count: more }) : t("+1 fallback")}</span>}
                </span>
              )
            },
          },
          { key: "audience", header: "Audience", hideOnMobile: true, cell: (r) => <span className="text-muted">{audienceLabel(r)}</span> },
          { key: "progress", header: "Progress", hideOnMobile: true, cell: (r) => <MiniProgress c={r} /> },
          {
            key: scheduledOnly ? "scheduled_at" : "created_at",
            header: scheduledOnly ? "Sends at" : "Created",
            sortable: true,
            cell: (r) => <span className="text-muted">{formatDate(scheduledOnly ? r.scheduled_at : r.created_at, scheduledOnly)}</span>,
          },
          {
            key: "__a",
            header: <span className="sr-only">Actions</span>,
            className: "w-12",
            cell: (r) => (
              <div onClick={(e) => e.stopPropagation()}>
                <Menu
                  trigger={(p) => (
                    <Button variant="ghost" size="icon-sm" aria-label="Campaign actions" {...p}>
                      <MoreHorizontal />
                    </Button>
                  )}
                  items={[
                    { label: "View report", icon: <Eye />, onSelect: () => router.push(`/campaigns/details?id=${r.id}`) },
                    {
                      label: "Send now",
                      icon: <Send />,
                      hidden: !["draft", "scheduled"].includes(r.status),
                      onSelect: async () => {
                        if (await confirm({ title: "Send this campaign now?", description: r.total_recipients ? t("It goes to {count} recipients immediately.", { count: formatNumber(r.total_recipients) }) : "It goes to everyone in its audience immediately.", confirmLabel: "Send now" }))
                          sendNow.mutate(r.id)
                      },
                    },
                    { label: "Unschedule", icon: <XCircle />, hidden: r.status !== "scheduled", onSelect: () => cancel.mutate(r.id) },
                    {
                      label: "Delete",
                      icon: <Trash2 />,
                      danger: true,
                      hidden: ["sending", "paused"].includes(r.status),
                      onSelect: async () => {
                        const sent = !["draft", "scheduled"].includes(r.status)
                        if (await confirm({ title: "Delete this campaign?", description: sent ? "Its report is removed. Messages already sent stay in the chats." : undefined, danger: true, confirmLabel: "Delete" })) remove.mutate(r.id)
                      },
                    },
                  ]}
                />
              </div>
            ),
          },
        ]}
      />
    </>
  )
}
