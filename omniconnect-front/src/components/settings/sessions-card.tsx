"use client"

import { useQuery } from "@tanstack/react-query"
import { LogOut, Monitor, Smartphone } from "lucide-react"
import { sessionsApi } from "@/api/auth.api"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Skeleton } from "@/components/ui/skeleton"
import { confirm } from "@/components/shared/confirm"
import { ErrorState } from "@/components/shared/states"
import { useMutate } from "@/hooks/use-mutate"
import { timeAgo } from "@/lib/utils"
import { useT } from "@/lib/i18n"

/** Every device this person is signed in on. */
export function SessionsCard() {
  const t = useT()
  const q = useQuery({ queryKey: ["auth-sessions"], queryFn: sessionsApi.list })
  const revoke = useMutate((id: number) => sessionsApi.revoke(id), { success: "Signed out of that device", invalidate: [["auth-sessions"]] })
  const revokeOthers = useMutate(() => sessionsApi.revokeOthers(), { success: "Signed out everywhere else", invalidate: [["auth-sessions"]] })
  const others = (q.data ?? []).filter((s) => !s.is_current).length
  return (
    <Card>
      <CardHeader
        title="Where you're signed in"
        description="Sign out of any device you don't recognise, then change your password."
        action={
          others > 0 && (
            <Button
              variant="outline"
              size="sm"
              loading={revokeOthers.isPending}
              onClick={async () => {
                if (await confirm({ title: "Sign out everywhere else?", description: "Every device except this one has to sign in again.", danger: true, confirmLabel: "Sign out" })) revokeOthers.mutate(undefined)
              }}
            >
              <LogOut /> Sign out everywhere else
            </Button>
          )
        }
      />
      <CardBody>
        {q.isLoading ? (
          <Skeleton className="h-20" />
        ) : q.error ? (
          <ErrorState error={q.error} onRetry={() => q.refetch()} />
        ) : (
          <ul className="divide-y divide-border rounded-xl border border-border">
            {q.data?.map((s) => {
              const phone = s.os === "iOS" || s.os === "Android"
              return (
                <li key={s.id} className="flex flex-wrap items-center gap-3 px-4 py-3">
                  <span className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-surface-2 text-muted [&_svg]:size-[18px]">{phone ? <Smartphone /> : <Monitor />}</span>
                  <div className="min-w-0 flex-1">
                    <p className="flex flex-wrap items-center gap-2 text-sm font-medium">
                      {s.browser && s.os ? t("{browser} on {os}", { browser: s.browser, os: s.os }) : s.browser || s.os || t("Unknown device")}
                      {s.is_current && <Badge tone="success">{t("This device")}</Badge>}
                    </p>
                    <p className="text-xs text-muted">
                      {[s.ip_address, s.business_name, s.is_current ? null : t("active {time}", { time: timeAgo(s.last_used_at ?? s.created_at) })].filter(Boolean).join(", ")}
                    </p>
                  </div>
                  {!s.is_current && (
                    <Button variant="ghost" size="sm" disabled={revoke.isPending} onClick={() => revoke.mutate(s.id)}>
                      Sign out
                    </Button>
                  )}
                </li>
              )
            })}
          </ul>
        )}
      </CardBody>
    </Card>
  )
}
