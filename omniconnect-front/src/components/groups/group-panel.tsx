"use client"

import { useQuery } from "@tanstack/react-query"
import { Check, Link2, RefreshCw, UserMinus, X } from "lucide-react"
import { Avatar } from "@/components/ui/avatar"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Skeleton } from "@/components/ui/skeleton"
import { CopyButton } from "@/components/shared/copy-button"
import { ErrorState } from "@/components/shared/states"
import { confirm } from "@/components/shared/confirm"
import { groupsApi } from "@/api/groups.api"
import { useMutate } from "@/hooks/use-mutate"
import { errorMessage } from "@/lib/http"
import { timeAgo } from "@/lib/utils"
import { T, useT } from "@/lib/i18n"

/** Participants, invite link and join requests for one group. */
export function GroupPanel({ groupId }: { groupId: string }) {
  const detail = useQuery({ queryKey: ["groups", groupId, "detail"], queryFn: () => groupsApi.get(groupId) })
  const invite = useQuery({ queryKey: ["groups", groupId, "invite"], queryFn: () => groupsApi.inviteLink(groupId) })
  const requests = useQuery({ queryKey: ["groups", groupId, "requests"], queryFn: () => groupsApi.joinRequests(groupId) })
  const t = useT()
  const inv = [["groups", groupId]]
  const resetLink = useMutate(() => groupsApi.resetInviteLink(groupId), { success: "New invite link created; the old one no longer works", invalidate: inv })
  const removeP = useMutate((wa: string) => groupsApi.removeParticipants(groupId, [wa]), { success: "Participant removed", invalidate: inv })
  const approve = useMutate((wa: string[]) => groupsApi.approve(groupId, wa), { success: "Request approved", invalidate: inv })
  const reject = useMutate((wa: string[]) => groupsApi.reject(groupId, wa), { success: "Request declined", invalidate: inv })
  const participants = detail.data?.participants ?? []
  const reqs = requests.data ?? []

  return (
    <div className="space-y-6 p-5">
      <section>
        <h3 className="mb-2 flex items-center gap-2 text-sm font-semibold">
          <Link2 className="size-4 text-primary" /> <T>Invite link</T>
        </h3>
        {invite.isLoading ? (
          <Skeleton className="h-10" />
        ) : invite.error ? (
          <p className="text-sm text-muted">{t(errorMessage(invite.error) || "Invite links aren't available for this group.")}</p>
        ) : (
          <div className="space-y-2">
            <code className="block break-all rounded-lg bg-surface-2 px-3 py-2 text-xs">{invite.data?.link}</code>
            <div className="flex gap-2">
              {invite.data?.link && <CopyButton value={invite.data.link} label="Copy link" />}
              <Button
                variant="ghost"
                size="sm"
                loading={resetLink.isPending}
                onClick={async () => {
                  if (await confirm({ title: "Reset the invite link?", description: "Anyone with the current link won't be able to join with it.", confirmLabel: "Reset link" }))
                    resetLink.mutate(undefined)
                }}
              >
                <RefreshCw /> Reset
              </Button>
            </div>
          </div>
        )}
      </section>

      {reqs.length > 0 && (
        <section>
          <h3 className="mb-2 flex items-center justify-between text-sm font-semibold">
            <T>Join requests</T> <Badge tone="accent">{reqs.length}</Badge>
          </h3>
          <ul className="space-y-1.5">
            {reqs.map((r) => (
              <li key={r.wa_id} className="flex items-center gap-2 rounded-lg border border-border px-2.5 py-2">
                <Avatar name={r.name ?? r.wa_id} size={28} />
                <div className="min-w-0 flex-1">
                  <p className="truncate text-sm">{r.name ?? `+${r.wa_id}`}</p>
                  {r.requested_at && <p className="text-[11px] text-muted">{timeAgo(r.requested_at)}</p>}
                </div>
                <Button variant="ghost" size="icon-sm" aria-label="Approve" onClick={() => approve.mutate([r.wa_id])}>
                  <Check className="text-success" />
                </Button>
                <Button variant="ghost" size="icon-sm" aria-label="Decline" onClick={() => reject.mutate([r.wa_id])}>
                  <X className="text-danger" />
                </Button>
              </li>
            ))}
          </ul>
          {reqs.length > 1 && (
            <Button variant="outline" size="sm" className="mt-2" onClick={() => approve.mutate(reqs.map((r) => r.wa_id))}>
              Approve all
            </Button>
          )}
        </section>
      )}

      <section>
        <h3 className="mb-2 text-sm font-semibold"><T>Participants</T> {participants.length > 0 && <span className="font-normal text-muted">({participants.length})</span>}</h3>
        {detail.isLoading ? (
          <Skeleton className="h-40" />
        ) : detail.error ? (
          <ErrorState error={detail.error} onRetry={() => detail.refetch()} />
        ) : participants.length === 0 ? (
          <p className="text-sm text-muted"><T>No participants yet. Share the invite link to add people.</T></p>
        ) : (
          <ul className="space-y-1">
            {participants.map((p) => (
              <li key={p.wa_id} className="group flex items-center gap-2 rounded-lg px-1.5 py-1.5 hover:bg-surface-2">
                <Avatar name={p.name ?? p.wa_id} size={28} />
                <div className="min-w-0 flex-1">
                  <p className="truncate text-sm">{p.name ?? `+${p.wa_id}`}</p>
                  {p.name && <p className="text-[11px] text-muted">+{p.wa_id}</p>}
                </div>
                {p.is_admin && <Badge tone="primary"><T>Admin</T></Badge>}
                {p.status === "pending" && <Badge tone="warning"><T>Invited</T></Badge>}
                <Button
                  variant="ghost"
                  size="icon-sm"
                  aria-label={t("Remove {name}", { name: p.name ?? p.wa_id })}
                  className="opacity-100 sm:opacity-0 sm:group-hover:opacity-100 sm:focus:opacity-100"
                  onClick={async () => {
                    if (await confirm({ title: t("Remove {name} from the group?", { name: p.name ?? `+${p.wa_id}` }), danger: true, confirmLabel: "Remove" })) removeP.mutate(p.wa_id)
                  }}
                >
                  <UserMinus />
                </Button>
              </li>
            ))}
          </ul>
        )}
      </section>
    </div>
  )
}
