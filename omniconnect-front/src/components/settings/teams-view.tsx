"use client"

import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { UserMinus, UserPlus, Users } from "lucide-react"
import { Avatar } from "@/components/ui/avatar"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Sheet } from "@/components/ui/dialog"
import { Select } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { CrudSection } from "@/components/shared/crud-page"
import { PageHeader } from "@/components/shared/page-header"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { teamsApi, usersApi } from "@/api/settings.api"
import { useMutate } from "@/hooks/use-mutate"
import { formatNumber } from "@/lib/utils"
import { useT } from "@/lib/i18n"
import type { Team } from "@/types/models"

function MembersSheet({ team, onClose }: { team: Team | null; onClose: () => void }) {
  const t = useT()
  const id = team?.id ?? ""
  const detail = useQuery({ queryKey: ["teams", "detail", id], queryFn: () => teamsApi.get(id), enabled: !!id })
  const users = useQuery({ queryKey: ["users", "names"], queryFn: usersApi.names, enabled: !!id })
  const [pick, setPick] = useState("")
  const keys = [["teams"]]
  const add = useMutate((uid: string) => teamsApi.addMembers(id, [uid]), {
    success: "Member added",
    invalidate: keys,
    onSuccess: () => setPick(""),
  })
  const remove = useMutate((uid: string) => teamsApi.removeMember(id, uid), { success: "Member removed", invalidate: keys })
  const members = detail.data?.members ?? []
  const available = (users.data ?? []).filter((u) => !members.some((m) => m.id === u.id))

  return (
    <Sheet open={!!team} onClose={onClose} title={team?.name ?? "Team"}>
      <div className="space-y-5 p-5">
        <div className="flex gap-2">
          <div className="flex-1">
            <Select value={pick} onChange={(e) => setPick(e.target.value)} aria-label={t("Add a member")}>
              <option value="">Add a member…</option>
              {available.map((u) => (
                <option key={u.id} value={u.id}>
                  {u.name}
                </option>
              ))}
            </Select>
          </div>
          <Button disabled={!pick} loading={add.isPending} onClick={() => add.mutate(pick)}>
            <UserPlus /> Add
          </Button>
        </div>
        {detail.isLoading ? (
          <Skeleton className="h-40" />
        ) : detail.error ? (
          <ErrorState error={detail.error} onRetry={() => detail.refetch()} />
        ) : members.length === 0 ? (
          <EmptyState compact icon={<Users />} title="No members yet" description="Add the people who should receive this team's conversations." />
        ) : (
          <ul className="divide-y divide-border rounded-xl border border-border">
            {members.map((m) => (
              <li key={m.id} className="flex items-center gap-3 px-3 py-2.5">
                <Avatar name={m.name} size={32} />
                <div className="min-w-0 flex-1">
                  <p className="truncate text-sm font-medium">{m.name}</p>
                  {m.email && <p className="truncate text-xs text-muted">{m.email}</p>}
                </div>
                <Button variant="ghost" size="icon-sm" aria-label={t("Remove {name}", { name: m.name })} onClick={() => remove.mutate(m.id)}>
                  <UserMinus />
                </Button>
              </li>
            ))}
          </ul>
        )}
      </div>
    </Sheet>
  )
}

export function TeamsView() {
  const tr = useT()
  const [open, setOpen] = useState<Team | null>(null)
  const users = useQuery({ queryKey: ["users", "names"], queryFn: usersApi.names })
  const memberOptions = (Array.isArray(users.data) ? users.data : []).map((u) => ({ value: u.id, label: u.name || u.email || u.id }))
  return (
    <>
      <PageHeader title="Teams" description="Group members so conversations can be routed to the right people." />
      <CrudSection<Team>
        queryKey={["teams"]}
        api={teamsApi}
        entity="Team"
        fields={[
          { name: "name", label: "Team name", required: true, max: 100 },
          { name: "description", label: "Description", type: "textarea", max: 255 },
          {
            name: "user_ids",
            label: "Members",
            type: "multiselect",
            options: memberOptions,
            hint: memberOptions.length ? "Chats routed to this team reach these people." : "Invite people under Settings › Team first.",
          },
        ]}
        toForm={(t) => ({ name: t.name, description: t.description ?? "", user_ids: (t.members ?? []).map((m) => m.id) })}
        toBody={(v) => ({ name: v.name, description: v.description ?? null, user_ids: Array.isArray(v.user_ids) ? v.user_ids : [] })}
        onRowClick={setOpen}
        rowActions={(t) => [{ label: "Manage members", icon: <Users />, onSelect: () => setOpen(t) }]}
        columns={[
          {
            key: "name",
            header: "Team",
            sortable: true,
            cell: (t) => (
              <div>
                <p className="flex items-center gap-2 font-medium">
                  {t.name}
                  {t.is_default && <Badge tone="primary">{tr("Default")}</Badge>}
                </p>
                {t.description && <p className="line-clamp-1 text-xs text-muted">{t.description}</p>}
              </div>
            ),
          },
          {
            key: "members",
            header: "Members",
            cell: (t) => (
              <div className="flex items-center gap-2">
                <div className="flex -space-x-2">
                  {(t.members ?? []).slice(0, 4).map((m) => (
                    <Avatar key={m.id} name={m.name} size={26} className="ring-2 ring-surface" />
                  ))}
                </div>
                <span className="text-muted">{formatNumber(t.members_count ?? t.members?.length ?? 0)}</span>
              </div>
            ),
          },
        ]}
        empty={{ title: "No teams yet", description: "Create teams like Sales or Support to route chats." }}
      />
      <MembersSheet team={open} onClose={() => setOpen(null)} />
    </>
  )
}
