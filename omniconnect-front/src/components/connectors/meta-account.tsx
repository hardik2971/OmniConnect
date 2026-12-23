"use client"

import { KeyRound, LogIn, Unplug } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Card } from "@/components/ui/card"
import { Skeleton } from "@/components/ui/skeleton"
import { confirm } from "@/components/shared/confirm"
import { useConnectedAccount } from "@/hooks/use-connected-account"
import { T, useT } from "@/lib/i18n"
import { formatDate } from "@/lib/utils"

/** The Facebook sign-in shared by Messenger, Instagram, ads and social posts. */
export function MetaAccountCard({ why }: { why: string }) {
  const t = useT()
  const { query, account: a, signIn, leaving, signOut } = useConnectedAccount("meta")
  if (query.isLoading) return <Skeleton className="mb-6 h-20 rounded-[var(--radius-lg)]" />
  if (!a) return null
  return (
    <Card className="mb-6 flex flex-col gap-3 p-4 sm:flex-row sm:items-center">
      <span className="flex size-10 shrink-0 items-center justify-center rounded-xl bg-info-soft text-info" aria-hidden>
        <KeyRound className="size-5" />
      </span>
      <div className="min-w-0 flex-1 text-sm">
        <p className="font-medium">{a.connected ? t("Signed in to Facebook as {name}", { name: a.name ?? "" }) : <T>Sign in to Facebook</T>}</p>
        <p className={a.last_error ? "text-danger" : "text-muted"}>
          {a.last_error
            ? t(a.last_error)
            : !a.configured
              ? t("Facebook isn't set up on this server yet. Ask your administrator to add the Meta app.")
              : a.connected && a.expires_at
                ? t("Sign in again before {date}.", { date: formatDate(a.expires_at) })
                : t(why)}
        </p>
      </div>
      <div className="flex flex-wrap gap-2">
        <Button variant={a.connected ? "outline" : "primary"} size="sm" disabled={!a.configured} loading={leaving} onClick={() => void signIn()}>
          <LogIn /> {a.connected ? "Sign in again" : "Sign in with Facebook"}
        </Button>
        {a.connected && (
          <Button
            variant="ghost"
            size="sm"
            loading={signOut.isPending}
            onClick={async () => {
              if (await confirm({ title: "Disconnect Facebook?", description: "Ads and social posts stop working here. Connected Messenger and Instagram chats keep working.", danger: true, confirmLabel: "Disconnect" }))
                signOut.mutate(undefined)
            }}
          >
            <Unplug /> Disconnect
          </Button>
        )}
      </div>
    </Card>
  )
}
