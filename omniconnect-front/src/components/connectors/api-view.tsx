"use client"

import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { Activity, Gauge, KeyRound, Plus, ShieldAlert, Trash2 } from "lucide-react"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { CopyButton } from "@/components/shared/copy-button"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { ResourceFormDialog } from "@/components/shared/resource-form"
import { StatCard } from "@/components/shared/stat-card"
import { confirm } from "@/components/shared/confirm"
import { ConnectorsNav, toOptions } from "@/components/connectors/connectors-nav"
import { connectorApiApi } from "@/api/connectors.api"
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import { env } from "@/lib/env"
import { formatDate, timeAgo } from "@/lib/utils"
import type { ApiToken } from "@/types/models"

export function ApiAccessView() {
  const usage = useQuery({ queryKey: ["connector-api", "usage"], queryFn: connectorApiApi.usage })
  const limits = useQuery({ queryKey: ["connector-api", "limits"], queryFn: connectorApiApi.limits })
  const scopes = useQuery({ queryKey: ["connector-api", "scopes"], queryFn: connectorApiApi.scopes })
  const list = useList<ApiToken>(["connector-api", "tokens"], (p) => connectorApiApi.tokens(p))
  const [creating, setCreating] = useState(false)
  const [revealed, setRevealed] = useState<ApiToken | null>(null)
  const create = useMutate(
    (v: Record<string, unknown>) =>
      connectorApiApi.createToken({ name: String(v.name), scopes: (v.scopes as string[]) ?? [], expires_at: (v.expires_at as string) || null }),
    { success: "API token created", invalidate: [["connector-api"]], onSuccess: (t) => setRevealed(t) },
  )
  const revoke = useMutate((id: string) => connectorApiApi.revokeToken(id), { success: "Token revoked", invalidate: [["connector-api"]] })
  const publicBase = `${env.apiUrl}/public`

  return (
    <>
      <PageHeader
        title="API access"
        description="Tokens that let your own systems send messages, manage contacts and read analytics."
        actions={
          <Button onClick={() => setCreating(true)}>
            <Plus /> New token
          </Button>
        }
      />
      <ConnectorsNav />
      <div className="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <StatCard label="Requests today" value={usage.data?.requests_today} loading={usage.isLoading} icon={<Activity />} />
        <StatCard label="Requests this month" value={usage.data?.requests_month} loading={usage.isLoading} tone="accent" hint={limits.data?.monthly_quota ? `of ${limits.data.monthly_quota.toLocaleString()} included` : undefined} />
        <StatCard label="Rate limit per minute" value={limits.data?.rate_limit_per_minute} loading={limits.isLoading} icon={<Gauge />} tone="info" />
        <StatCard label="Active tokens" value={list.pagination?.total ?? list.items.length} loading={list.isLoading} icon={<KeyRound />} tone="warning" hint={limits.data?.max_tokens ? `max ${limits.data.max_tokens}` : undefined} />
      </div>
      <div className="mb-6 flex flex-col gap-2 rounded-[var(--radius-lg)] border border-border bg-surface p-4 sm:flex-row sm:items-center">
        <div className="min-w-0 flex-1">
          <p className="text-sm font-medium">Base URL</p>
          <p className="truncate font-mono text-xs text-muted">{publicBase}</p>
          <p className="mt-1 text-xs text-muted">
            Send <code className="font-mono">Authorization: Bearer &lt;token&gt;</code>. The OpenAPI spec is at <code className="font-mono">/public/openapi.json</code>.
          </p>
        </div>
        <CopyButton value={publicBase} label="Copy URL" />
      </div>
      <DataTable<ApiToken>
        rows={list.items}
        rowKey={(t) => t.id}
        loading={list.isLoading}
        fetching={list.isFetching}
        error={list.error}
        onRetry={() => list.refetch()}
        pagination={list.pagination}
        onPageChange={list.setPage}
        search={list.search}
        onSearch={list.setSearch}
        searchPlaceholder="Search tokens"
        empty={{
          title: "No API tokens yet",
          description: "Create a token to connect your CRM, website or backend.",
          action: (
            <Button size="sm" onClick={() => setCreating(true)}>
              <Plus /> New token
            </Button>
          ),
        }}
        columns={[
          {
            key: "name",
            header: "Token",
            cell: (t) => (
              <div>
                <p className="font-medium">{t.name}</p>
                {t.prefix && <p className="font-mono text-xs text-muted">{t.prefix}…</p>}
              </div>
            ),
          },
          {
            key: "scopes",
            header: "Scopes",
            cell: (t) => (
              <div className="flex max-w-xs flex-wrap gap-1">
                {t.scopes.slice(0, 3).map((s) => <Badge key={s} tone="primary">{s}</Badge>)}
                {t.scopes.length > 3 && <Badge>+{t.scopes.length - 3}</Badge>}
              </div>
            ),
          },
          { key: "used", header: "Last used", hideOnMobile: true, cell: (t) => <span className="text-muted">{t.last_used_at ? timeAgo(t.last_used_at) : "Never"}</span> },
          { key: "expires", header: "Expires", hideOnMobile: true, cell: (t) => <span className="text-muted">{t.expires_at ? formatDate(t.expires_at) : "Never"}</span> },
          {
            key: "revoke",
            header: <span className="sr-only">Revoke</span>,
            className: "text-right",
            cell: (t) => (
              <Button
                variant="ghost"
                size="sm"
                className="text-danger hover:bg-danger-soft hover:text-danger"
                onClick={async () => {
                  if (await confirm({ title: `Revoke “${t.name}”?`, description: "Anything using this token stops working immediately.", danger: true, confirmLabel: "Revoke token" }))
                    revoke.mutate(t.id)
                }}
              >
                <Trash2 /> Revoke
              </Button>
            ),
          },
        ]}
      />
      <ResourceFormDialog
        open={creating}
        onClose={() => setCreating(false)}
        title="New API token"
        submitLabel="Create token"
        size="lg"
        onSubmit={(v) => create.mutateAsync(v)}
        fields={[
          { name: "name", label: "Token name", required: true, placeholder: "e.g. CRM sync", full: true },
          { name: "scopes", label: "Scopes", type: "multiselect", required: true, options: toOptions(scopes.data) },
          { name: "expires_at", label: "Expires (optional)", type: "date", full: true },
        ]}
      />
      <Dialog
        open={!!revealed}
        onClose={() => setRevealed(null)}
        title="Copy your token now"
        description="For your security it won't be shown again."
        footer={<Button onClick={() => setRevealed(null)}>I&apos;ve saved it</Button>}
      >
        <div className="space-y-3">
          <div className="break-all rounded-xl border border-border bg-surface-2 p-3 font-mono text-sm">{revealed?.token ?? "The API didn't return the token value."}</div>
          {revealed?.token && <CopyButton value={revealed.token} label="Copy token" />}
          <p className="flex items-start gap-2 text-xs text-muted">
            <ShieldAlert className="mt-0.5 size-3.5 shrink-0 text-warning" /> Store it in a secret manager. Anyone with this token can act on your workspace within its scopes.
          </p>
        </div>
      </Dialog>
    </>
  )
}
