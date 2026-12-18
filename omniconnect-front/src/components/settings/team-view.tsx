"use client"

import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { Crown, KeyRound, LogOut, Mail, UserCheck, UserX } from "lucide-react"
import { Avatar } from "@/components/ui/avatar"
import { Badge, StatusBadge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input, Select } from "@/components/ui/input"
import { CrudSection } from "@/components/shared/crud-page"
import { PageHeader } from "@/components/shared/page-header"
import { confirm } from "@/components/shared/confirm"
import type { FieldDef } from "@/components/shared/resource-form"
import { usersApi } from "@/api/settings.api"
import { useMutate } from "@/hooks/use-mutate"
import { CHANNELS } from "@/lib/channels"
import { ASSIGNABLE_ROLES, ROLE_LABELS } from "@/lib/rbac"
import { timeAgo } from "@/lib/utils"
import { useT } from "@/lib/i18n"
import { useAuthStore } from "@/store/auth-store"
import type { User } from "@/types/models"

const roleOptions = ASSIGNABLE_ROLES.map((r) => ({ value: r, label: ROLE_LABELS[r] }))

const baseFields: FieldDef[] = [
  { name: "name", label: "Full name", required: true },
  { name: "email", label: "Email", type: "email", required: true, hint: "Where the invitation goes. It can't be changed later." },
  { name: "phone", label: "Phone", type: "tel" },
  { name: "roles", label: "Roles", type: "multiselect", options: roleOptions, required: true, hint: "Administrators can open every part of the workspace." },
]

function TransferDialog({ open, onClose }: { open: boolean; onClose: () => void }) {
  const me = useAuthStore((s) => s.user)
  const users = useQuery({ queryKey: ["users", "names"], queryFn: usersApi.names, enabled: open })
  const [userId, setUserId] = useState("")
  const [password, setPassword] = useState("")
  const m = useMutate(() => usersApi.transferOwnership({ user_id: userId, password: password || undefined }), {
    success: "Ownership transferred",
    invalidate: [["users"], ["me"]],
    onSuccess: onClose,
  })
  return (
    <Dialog
      open={open}
      onClose={onClose}
      title="Transfer ownership"
      description="The new owner gets full control, including billing. You'll become an administrator."
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button variant="danger" disabled={!userId} loading={m.isPending} onClick={() => m.mutate(undefined)}>
            Transfer ownership
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        <Field label="New owner">
          <Select value={userId} onChange={(e) => setUserId(e.target.value)}>
            <option value="">Choose a member…</option>
            {(users.data ?? [])
              .filter((u) => u.id !== me?.id)
              .map((u) => (
                <option key={u.id} value={u.id}>
                  {u.name}
                </option>
              ))}
          </Select>
        </Field>
        <Field label="Your password" htmlFor="tr-pw">
          <Input id="tr-pw" type="password" value={password} onChange={(e) => setPassword(e.target.value)} />
        </Field>
      </div>
    </Dialog>
  )
}

export function TeamView() {
  const t = useT()
  const me = useAuthStore((s) => s.user)
  const roles = useAuthStore((s) => s.roles)
  const isOwner = roles.includes("owner")
  const [transfer, setTransfer] = useState(false)
  const channelOptions = useQuery({ queryKey: ["users", "channel-options"], queryFn: usersApi.channelOptions, enabled: roles.includes("owner") || roles.includes("administrator") })
  const channelNames = new Map((channelOptions.data ?? []).map((o) => [o.key, o.name]))
  const inviteFields: FieldDef[] = [
    ...baseFields,
    {
      name: "channel_access",
      label: "Channels",
      type: "multiselect",
      full: true,
      options: (channelOptions.data ?? []).map((o) => ({ value: o.key, label: o.connection_id ? `${CHANNELS[o.channel]?.label ?? o.channel}: ${o.name}` : o.name })),
      hint: "Chats this member can open and answer. Leave empty for every channel.",
      showWhen: (v) => !(Array.isArray(v.roles) && v.roles.includes("administrator")),
    },
  ]
  const reset = useMutate((id: string) => usersApi.resetPassword(id), { success: "Password reset email sent" })
  const logout = useMutate((id: string) => usersApi.logoutSessions(id), { success: "Signed out of all devices" })
  const resend = useMutate((id: string) => usersApi.resendInvitation(id), { success: "Invitation sent again", invalidate: [["users"]] })
  const setActive = useMutate((v: { id: string; active: boolean }) => usersApi.update(v.id, { is_active: v.active }), {
    success: "Member updated",
    invalidate: [["users"]],
  })

  return (
    <>
      <PageHeader
        title="Members"
        description="Invite teammates and decide what each role can open."
        actions={
          isOwner && (
            <Button variant="outline" onClick={() => setTransfer(true)}>
              <Crown /> Transfer ownership
            </Button>
          )
        }
      />
      <CrudSection<User>
        queryKey={["users"]}
        api={usersApi}
        entity="Member"
        createLabel="Invite member"
        fields={inviteFields}
        formSize="lg"
        toForm={(u) => ({ name: u.name, email: u.email, phone: u.phone ?? "", roles: u.roles ?? [], channel_access: u.channel_access ?? [] })}
        toBody={(v) => ({
          name: typeof v.name === "string" ? v.name.trim() : v.name,
          email: v.email,
          phone: typeof v.phone === "string" && v.phone.trim() ? v.phone.trim() : null,
          roles: Array.isArray(v.roles) ? v.roles : [],
          channel_access: Array.isArray(v.channel_access) && v.channel_access.length ? v.channel_access : null,
        })}
        columns={[
          {
            key: "name",
            header: "Member",
            sortable: true,
            cell: (u) => (
              <div className="flex items-center gap-3">
                <Avatar name={u.name} src={u.avatar_url} size={34} />
                <div className="min-w-0">
                  <p className="truncate font-medium">
                    {u.name || u.email} {u.id === me?.id && <span className="text-xs font-normal text-muted">{t("(you)")}</span>}
                  </p>
                  <p className="truncate text-xs text-muted">{u.email}</p>
                </div>
              </div>
            ),
          },
          {
            key: "roles",
            header: "Roles",
            cell: (u) => (
              <div className="flex flex-wrap gap-1">
                {(u.roles ?? []).map((r) => (
                  <Badge key={r} tone={r === "owner" ? "accent" : r === "administrator" ? "primary" : "neutral"}>
                    {ROLE_LABELS[r] ? t(ROLE_LABELS[r]) : r}
                  </Badge>
                ))}
              </div>
            ),
          },
          { key: "status", header: "Status", hideOnMobile: true, cell: (u) => <StatusBadge status={u.status ?? "active"} /> },
          {
            key: "teams",
            header: "Teams",
            hideOnMobile: true,
            cell: (u) => <span className="text-muted">{(Array.isArray(u.teams) ? u.teams : []).map((t) => t.name).join(", ") || "—"}</span>,
          },
          {
            key: "channel_access",
            header: "Channels",
            hideOnMobile: true,
            cell: (u) =>
              u.channel_access?.length && !u.is_owner && !u.roles?.includes("administrator") ? (
                <span className="text-muted">{u.channel_access.map((k) => channelNames.get(k) ?? t("Removed channel")).join(", ")}</span>
              ) : (
                <span className="text-muted">{t("All channels")}</span>
              ),
          },
          { key: "last_login_at", header: "Last active", hideOnMobile: true, cell: (u) => <span className="text-muted">{u.last_login_at ? timeAgo(u.last_login_at) : t("Never")}</span> },
        ]}
        rowActions={(u) => [
          { label: "Resend invitation", icon: <Mail />, onSelect: () => resend.mutate(u.id), hidden: u.status !== "invited" },
          { label: "Send password reset", icon: <KeyRound />, onSelect: () => reset.mutate(u.id), hidden: u.id === me?.id || u.status === "invited" },
          {
            label: u.status === "disabled" ? "Enable access" : "Disable access",
            icon: u.status === "disabled" ? <UserCheck /> : <UserX />,
            hidden: u.id === me?.id || !!u.is_owner,
            onSelect: async () => {
              const enable = u.status === "disabled"
              if (
                enable ||
                (await confirm({ title: t("Disable {name}?", { name: u.name }), description: "They are signed out and can't open this workspace until you enable them again.", danger: true, confirmLabel: "Disable" }))
              )
                setActive.mutate({ id: u.id, active: enable })
            },
          },
          {
            label: "Sign out everywhere",
            icon: <LogOut />,
            hidden: u.id === me?.id,
            onSelect: async () => {
              if (await confirm({ title: t("Sign {name} out of every device?", { name: u.name }), confirmLabel: "Sign out" })) logout.mutate(u.id)
            },
          },
        ]}
        empty={{ title: "Just you so far", description: "Invite teammates to share the inbox and campaigns." }}
      />
      <TransferDialog open={transfer} onClose={() => setTransfer(false)} />
    </>
  )
}
