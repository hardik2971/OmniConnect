"use client"

import { useState } from "react"
import Link from "next/link"
import { keepPreviousData, useQuery } from "@tanstack/react-query"
import { Activity, Gauge, KeyRound, Pause, Play, Plus, ShieldAlert, ShieldCheck, Trash2 } from "lucide-react"
import { Badge, StatusBadge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input, Textarea } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { CopyButton } from "@/components/shared/copy-button"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { PlanLock } from "@/components/billing/plan-lock"
import { StatCard } from "@/components/shared/stat-card"
import { confirm } from "@/components/shared/confirm"
import { ConnectorsNav } from "@/components/connectors/connectors-nav"
import { Tabs } from "@/components/ui/tabs"
import { connectorApiApi, type CreateTokenBody, type ScopeGroup, type TokenStatusFilter } from "@/api/connectors.api"
import { useDebounce } from "@/hooks/use-debounce"
import { useMutate } from "@/hooks/use-mutate"
import { ApiError } from "@/lib/http"
import { env } from "@/lib/env"
import { formatDate, timeAgo } from "@/lib/utils"
import type { ApiToken } from "@/types/models"

const STATUS_TABS: { value: TokenStatusFilter; label: string }[] = [
  { value: "active", label: "Active" },
  { value: "paused", label: "Paused" },
  { value: "expired", label: "Expired" },
  { value: "revoked", label: "Revoked" },
  { value: "all", label: "All" },
]

function tomorrow() {
  return new Date(Date.now() + 86400_000).toISOString().slice(0, 10)
}

const IP_HINT = "One IP address or CIDR range per line, e.g. 203.0.113.10 or 203.0.113.0/24. Leave empty to allow any address."

const parseIps = (text: string) => text.split(/[\s,]+/).filter(Boolean)

/** Edit which IP addresses may use an existing token. */
function AllowedIpsDialog({ token, onClose, onSave }: { token: ApiToken; onClose: () => void; onSave: (ips: string[]) => Promise<unknown> }) {
  const [ips, setIps] = useState((token.allowed_ips ?? []).join("\n"))
  const [error, setError] = useState("")
  const [busy, setBusy] = useState(false)

  const submit = async () => {
    setBusy(true)
    setError("")
    try {
      await onSave(parseIps(ips))
      onClose()
    } catch (e) {
      setError(e instanceof ApiError ? (Object.values(e.errors ?? {})[0]?.[0] ?? e.message) : "Couldn't save the allowed IPs")
    } finally {
      setBusy(false)
    }
  }

  return (
    <Dialog
      open
      onClose={onClose}
      title={`Allowed IPs for “${token.name}”`}
      description="Requests from any other address are refused as soon as you save."
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button loading={busy} onClick={submit}>
            Save
          </Button>
        </>
      }
    >
      <Field label="Allowed IP addresses" hint={IP_HINT} error={error} htmlFor="edit-token-ips">
        <Textarea id="edit-token-ips" rows={5} className="font-mono" value={ips} onChange={(e) => setIps(e.target.value)} />
      </Field>
    </Dialog>
  )
}

/** Create-token dialog: name, scopes grouped exactly as ConnectorScopes::groups(), optional expiry date. */
function CreateTokenDialog({
  open,
  onClose,
  groups,
  loadingScopes,
  onCreate,
}: {
  open: boolean
  onClose: () => void
  groups: ScopeGroup[]
  loadingScopes: boolean
  onCreate: (body: CreateTokenBody) => Promise<unknown>
}) {
  const [name, setName] = useState("")
  const [scopes, setScopes] = useState<string[]>([])
  const [expires, setExpires] = useState("")
  const [ips, setIps] = useState("")
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [busy, setBusy] = useState(false)

  const reset = () => {
    setName("")
    setScopes([])
    setExpires("")
    setIps("")
    setErrors({})
  }
  const close = () => {
    reset()
    onClose()
  }
  const toggle = (s: string) => setScopes((cur) => (cur.includes(s) ? cur.filter((x) => x !== s) : [...cur, s]))
  const toggleGroup = (g: ScopeGroup) => {
    const all = g.scopes.map((s) => s.scope)
    const on = all.every((s) => scopes.includes(s))
    setScopes((cur) => (on ? cur.filter((x) => !all.includes(x)) : Array.from(new Set([...cur, ...all]))))
  }

  const submit = async () => {
    const errs: Record<string, string> = {}
    if (!name.trim()) errs.name = "Token name is required"
    if (!scopes.length) errs.scopes = "Pick at least one scope"
    setErrors(errs)
    if (Object.keys(errs).length) return
    setBusy(true)
    try {
      // A date means "valid until the end of that day" in the user's timezone.
      const expires_at = expires ? new Date(`${expires}T23:59:59`).toISOString() : null
      await onCreate({ name: name.trim(), scopes, expires_at, allowed_ips: parseIps(ips) })
      reset()
      onClose()
    } catch (e) {
      if (e instanceof ApiError && e.errors) {
        setErrors(Object.fromEntries(Object.entries(e.errors).map(([k, v]) => [k.split(".")[0], v[0]])))
      }
    } finally {
      setBusy(false)
    }
  }

  return (
    <Dialog
      open={open}
      onClose={close}
      title="New API token"
      description="Pick only the scopes this integration needs."
      size="lg"
      footer={
        <>
          <Button variant="ghost" onClick={close}>
            Cancel
          </Button>
          <Button loading={busy} onClick={submit}>
            Create token
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        <Field label="Token name" required error={errors.name} htmlFor="token-name">
          <Input id="token-name" value={name} onChange={(e) => setName(e.target.value)} placeholder="e.g. CRM sync" maxLength={255} />
        </Field>
        <Field label="Scopes" required error={errors.scopes}>
          {loadingScopes ? (
            <Skeleton className="h-40 rounded-xl" />
          ) : (
            <div className="scrollbar-thin max-h-80 space-y-3 overflow-y-auto rounded-xl border border-border p-3">
              {groups.map((g) => {
                const allOn = g.scopes.every((s) => scopes.includes(s.scope))
                return (
                  <div key={g.group}>
                    <div className="mb-1.5 flex items-center justify-between">
                      <p className="text-[13px] font-semibold">{g.group}</p>
                      <button type="button" className="text-xs text-primary hover:underline" onClick={() => toggleGroup(g)}>
                        {allOn ? "Clear" : "Select all"}
                      </button>
                    </div>
                    <div className="space-y-1">
                      {g.scopes.map((s) => (
                        <label key={s.scope} className="flex cursor-pointer items-start gap-2 rounded-lg px-1.5 py-1 hover:bg-surface-2">
                          <input type="checkbox" className="mt-0.5 accent-[var(--primary)]" checked={scopes.includes(s.scope)} onChange={() => toggle(s.scope)} />
                          <span className="min-w-0">
                            <span className="block font-mono text-xs">{s.scope}</span>
                            <span className="block text-xs text-muted">{s.description}</span>
                          </span>
                        </label>
                      ))}
                    </div>
                  </div>
                )
              })}
            </div>
          )}
        </Field>
        <Field label="Expires on (optional)" hint="Leave empty for a token that never expires." error={errors.expires_at} htmlFor="token-expires">
          <Input id="token-expires" type="date" min={tomorrow()} value={expires} onChange={(e) => setExpires(e.target.value)} />
        </Field>
        <Field label="Allowed IP addresses (optional)" hint={IP_HINT} error={errors.allowed_ips} htmlFor="token-ips">
          <Textarea id="token-ips" rows={3} className="font-mono" value={ips} onChange={(e) => setIps(e.target.value)} />
        </Field>
      </div>
    </Dialog>
  )
}

export function ApiAccessView() {
  const usage = useQuery({ queryKey: ["connector-api", "usage"], queryFn: connectorApiApi.usage })
  const limits = useQuery({ queryKey: ["connector-api", "limits"], queryFn: connectorApiApi.limits })
  const scopes = useQuery({ queryKey: ["connector-api", "scopes"], queryFn: connectorApiApi.scopes })
  // Tokens are paginated and filtered on the API; the default view shows active tokens only.
  const [status, setStatus] = useState<TokenStatusFilter>("active")
  const [page, setPage] = useState(1)
  const [search, setSearchRaw] = useState("")
  const debounced = useDebounce(search.trim(), 300)
  const tokens = useQuery({
    queryKey: ["connector-api", "tokens", { status, page, search: debounced }],
    queryFn: () => connectorApiApi.tokens({ status, page, per_page: 20, search: debounced || undefined }),
    placeholderData: keepPreviousData,
  })
  const setSearch = (v: string) => {
    setSearchRaw(v)
    setPage(1)
  }
  const [creating, setCreating] = useState(false)
  const [revealed, setRevealed] = useState<ApiToken | null>(null)
  const create = useMutate((body: CreateTokenBody) => connectorApiApi.createToken(body), {
    success: "API token created",
    invalidate: [["connector-api"]],
    onSuccess: (t) => setRevealed(t),
  })
  const [editingIps, setEditingIps] = useState<ApiToken | null>(null)
  const saveIps = useMutate((v: { id: string; ips: string[] }) => connectorApiApi.updateToken(v.id, { allowed_ips: v.ips }), {
    success: "Allowed IPs updated",
    invalidate: [["connector-api"]],
    silent: true, // the dialog shows the error
  })
  const setActive = useMutate((v: { id: string; is_active: boolean }) => connectorApiApi.updateToken(v.id, { is_active: v.is_active }), {
    success: (t) => (t.is_active === false ? "Token paused" : "Token is working again"),
    invalidate: [["connector-api"]],
  })
  const revoke = useMutate((id: string) => connectorApiApi.revokeToken(id), { success: "Token revoked", invalidate: [["connector-api"]] })
  const publicBase = `${env.apiUrl}/public`

  const rows = tokens.data?.items ?? []
  const counts = tokens.data?.counts
  const activeCount = counts?.active
  const windowSeconds = limits.data?.rate_limit_window_seconds
  const generalLimit = limits.data?.rate_limits_by_group?.general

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
      <PlanLock feature="developer_api" title="Your plan doesn't include the developer API" description="New API keys need a plan with the developer API." />
      <div className="mb-6 grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <StatCard
          label="Requests this month"
          value={usage.data?.monthly_used}
          loading={usage.isLoading}
          icon={<Activity />}
          hint={usage.data?.monthly_limit ? `of ${usage.data.monthly_limit.toLocaleString()} included` : undefined}
        />
        <StatCard
          label="Failed requests this month"
          value={usage.data?.failed_calls}
          loading={usage.isLoading}
          tone="accent"
          hint={usage.data?.rate_limited_calls ? `${usage.data.rate_limited_calls.toLocaleString()} rate-limited` : undefined}
        />
        <StatCard
          label="Rate limit"
          value={generalLimit}
          loading={limits.isLoading}
          icon={<Gauge />}
          tone="info"
          hint={windowSeconds ? `requests per ${windowSeconds} seconds` : undefined}
        />
        <StatCard label="Active tokens" value={activeCount} loading={tokens.isLoading && !counts} icon={<KeyRound />} tone="warning" />
      </div>
      <div className="mb-6 flex flex-col gap-2 rounded-[var(--radius-lg)] border border-border bg-surface p-4 sm:flex-row sm:items-center">
        <div className="min-w-0 flex-1">
          <p className="text-sm font-medium">Base URL</p>
          <p className="truncate font-mono text-xs text-muted">{publicBase}</p>
          <p className="mt-1 text-xs text-muted">
            Send <code className="font-mono">Authorization: Bearer &lt;token&gt;</code>. See the{" "}
            <Link href="/connectors/reference" className="font-medium text-primary hover:underline">
              API reference
            </Link>{" "}
            for every endpoint.
          </p>
        </div>
        <CopyButton value={publicBase} label="Copy URL" />
      </div>
      <Tabs<TokenStatusFilter>
        className="mb-3"
        size="sm"
        value={status}
        onChange={(v) => {
          setStatus(v)
          setPage(1)
        }}
        items={STATUS_TABS.map((t) => ({ ...t, count: counts?.[t.value] }))}
      />
      <DataTable<ApiToken>
        rows={rows}
        pagination={tokens.data?.pagination}
        onPageChange={setPage}
        rowKey={(t) => t.id}
        loading={tokens.isLoading}
        fetching={tokens.isFetching}
        error={tokens.error}
        onRetry={() => tokens.refetch()}
        search={search}
        onSearch={setSearch}
        searchPlaceholder="Search tokens"
        empty={
          search
            ? { title: "No tokens match your search" }
            : status !== "active"
              ? { title: status === "all" ? "No API tokens yet" : `No ${status} tokens` }
              : {
                title: "No API tokens yet",
                description: "Create a token to connect your CRM, website or backend.",
                action: (
                  <Button size="sm" onClick={() => setCreating(true)}>
                    <Plus /> New token
                  </Button>
                ),
              }
        }
        columns={[
          {
            key: "name",
            header: "Token",
            cell: (t) => (
              <div>
                <p className="font-medium">{t.name}</p>
                {t.token_prefix && <p className="font-mono text-xs text-muted">{t.token_prefix}…</p>}
              </div>
            ),
          },
          {
            key: "scopes",
            header: "Scopes",
            cell: (t) => {
              const list = t.scopes ?? []
              return (
                <div className="flex max-w-xs flex-wrap gap-1">
                  {list.slice(0, 3).map((s) => (
                    <Badge key={s} tone="primary">
                      {s}
                    </Badge>
                  ))}
                  {list.length > 3 && <Badge>+{list.length - 3}</Badge>}
                </div>
              )
            },
          },
          { key: "status", header: "Status", cell: (t) => <StatusBadge status={t.status} /> },
          {
            key: "ips",
            header: "Allowed IPs",
            hideOnMobile: true,
            cell: (t) => (
              <span className="text-muted" title={t.allowed_ips?.join(", ")}>
                {t.allowed_ips?.length ? `${t.allowed_ips.length} allowed` : "Any"}
              </span>
            ),
          },
          {
            key: "used",
            header: "Last used",
            hideOnMobile: true,
            cell: (t) => (
              <span className="text-muted">
                {t.last_used_at ? timeAgo(t.last_used_at) : "Never"}
                {t.usage_count ? `, ${t.usage_count.toLocaleString()} calls` : ""}
              </span>
            ),
          },
          {
            key: "expires",
            header: "Expires",
            hideOnMobile: true,
            cell: (t) => (
              <span className="text-muted">{t.revoked_at ? `Revoked ${formatDate(t.revoked_at)}` : t.expires_at ? formatDate(t.expires_at) : "Never"}</span>
            ),
          },
          {
            key: "revoke",
            header: <span className="sr-only">Actions</span>,
            className: "text-right",
            cell: (t) =>
              t.status === "revoked" ? null : (
                <div className="flex justify-end gap-1">
                  {t.status !== "expired" && (
                    <Button variant="ghost" size="sm" disabled={setActive.isPending} onClick={() => setActive.mutate({ id: t.id, is_active: t.status === "paused" })}>
                      {t.status === "paused" ? <Play /> : <Pause />} {t.status === "paused" ? "Resume" : "Pause"}
                    </Button>
                  )}
                  <Button variant="ghost" size="sm" onClick={() => setEditingIps(t)}>
                    <ShieldCheck /> Allowed IPs
                  </Button>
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
                </div>
              ),
          },
        ]}
      />
      <CreateTokenDialog open={creating} onClose={() => setCreating(false)} groups={scopes.data ?? []} loadingScopes={scopes.isLoading} onCreate={(body) => create.mutateAsync(body)} />
      {editingIps && (
        <AllowedIpsDialog key={editingIps.id} token={editingIps} onClose={() => setEditingIps(null)} onSave={(ips) => saveIps.mutateAsync({ id: editingIps.id, ips })} />
      )}
      <Dialog
        open={!!revealed}
        onClose={() => setRevealed(null)}
        title="Copy your token now"
        description="For your security it won't be shown again."
        footer={<Button onClick={() => setRevealed(null)}>I&apos;ve saved it</Button>}
      >
        <div className="space-y-3">
          <div className="break-all rounded-xl border border-border bg-surface-2 p-3 font-mono text-sm">{revealed?.token}</div>
          {revealed?.token && <CopyButton value={revealed.token} label="Copy token" />}
          <p className="flex items-start gap-2 text-xs text-muted">
            <ShieldAlert className="mt-0.5 size-3.5 shrink-0 text-warning" /> Store it in a secret manager. Anyone with this token can act on your workspace within its scopes.
          </p>
        </div>
      </Dialog>
    </>
  )
}
