"use client"

import { useState } from "react"
import { useQuery, type UseQueryResult } from "@tanstack/react-query"
import { Plug, RefreshCw, Unplug } from "lucide-react"
import { accountsApi, type AccountProvider, type ConnectedAccount } from "@/api/channels.api"
import { staffApi } from "@/api/crm.api"
import { Button } from "@/components/ui/button"
import { Field, Input, Select } from "@/components/ui/input"
import { FieldMappingButton } from "@/components/connectors/field-mapping-dialog"
import { IntegrationCard } from "@/components/connectors/integration-card"
import { confirm } from "@/components/shared/confirm"
import { useConnectedAccount } from "@/hooks/use-connected-account"
import { useMutate } from "@/hooks/use-mutate"
import { useT } from "@/lib/i18n"
import { formatNumber, timeAgo } from "@/lib/utils"
import type { IntegrationStatus } from "@/types/models"

const inv = { invalidate: [["connected-accounts"]] }

/** The card of an account people sign in to; `children` shows once it is connected. */
function AccountCard({
  provider,
  name,
  letter,
  hue,
  description,
  disconnectNote,
  children,
}: {
  provider: AccountProvider
  name: string
  letter: string
  hue: number
  description: string
  disconnectNote: string
  children: (a: ConnectedAccount) => React.ReactNode
}) {
  const t = useT()
  const { query, account: a, signIn, leaving, signOut } = useConnectedAccount(provider)
  const status = { ...query, data: a && { connected: a.connected, account: a.name, connected_at: a.connected_at } } as unknown as UseQueryResult<IntegrationStatus>
  return (
    <IntegrationCard name={name} letter={letter} hue={hue} status={status} description={description}>
      {a?.last_error && (
        <p role="alert" className="text-xs text-danger">
          {t(a.last_error)}
        </p>
      )}
      {a && !a.configured && <p className="text-xs text-muted">{t("{name} isn't set up on this server yet. Ask your administrator to add its keys.", { name })}</p>}
      {a?.connected && children(a)}
      <div className="flex flex-wrap gap-2">
        {(!a?.connected || a.last_error) && (
          <Button size="sm" disabled={!a?.configured} loading={leaving} onClick={() => void signIn()}>
            <Plug /> {a?.connected ? "Connect again" : `Connect ${name}`}
          </Button>
        )}
        {a?.connected && (
          <Button
            variant="ghost"
            size="sm"
            loading={signOut.isPending}
            onClick={async () => {
              if (await confirm({ title: `Disconnect ${name}?`, description: disconnectNote, danger: true, confirmLabel: "Disconnect" })) signOut.mutate(undefined)
            }}
          >
            <Unplug /> Disconnect
          </Button>
        )}
      </div>
    </IntegrationCard>
  )
}

function CalendarOwner({ a }: { a: ConnectedAccount }) {
  const staff = useQuery({ queryKey: ["staff", "all"], queryFn: () => staffApi.list({ per_page: 100 }) })
  const save = useMutate((id: string | null) => accountsApi.settings("google_calendar", { staff_member_id: id }), { success: "Saved", ...inv })
  return (
    <Field label="Whose calendar is this?" htmlFor="gcal-staff" hint="Busy times in it block bookings for this person. Their appointments are added to it.">
      <Select id="gcal-staff" className="h-9" value={a.settings.staff_member_id ?? ""} disabled={save.isPending || staff.isLoading} onChange={(e) => save.mutate(e.target.value || null)}>
        <option value="">Nobody yet</option>
        {(staff.data?.items ?? []).map((s) => (
          <option key={s.id} value={s.id}>
            {s.name}
          </option>
        ))}
      </Select>
    </Field>
  )
}

export function GoogleCalendarCard() {
  return (
    <AccountCard
      provider="google_calendar"
      name="Google Calendar"
      letter="31"
      hue={212}
      description="Put appointments in a Google calendar and don't offer times that are already busy there."
      disconnectNote="Appointments stop going to the calendar, and busy times there no longer block bookings. Events already added stay."
    >
      {(a) => <CalendarOwner a={a} />}
    </AccountCard>
  )
}

function CrmControls({ a, provider }: { a: ConnectedAccount; provider: "salesforce" | "zoho" }) {
  const t = useT()
  const [code, setCode] = useState(a.settings.country_code ?? "")
  const running = a.sync?.status === "running"
  const save = useMutate((v: string) => accountsApi.settings(provider, { country_code: v || null }), { success: "Saved", ...inv })
  const sync = useMutate(() => accountsApi.sync(provider), { success: "Copying contacts. This can take a few minutes.", invalidate: [["connected-accounts"], ["contacts"]] })
  const s = a.sync
  const { signIn } = useConnectedAccount(provider)
  return (
    <>
      <form
        className="flex items-end gap-2"
        onSubmit={(e) => {
          e.preventDefault()
          save.mutate(code.replace(/\D/g, ""))
        }}
      >
        <Field label="Country code for numbers without one" htmlFor={`cc-${provider}`} className="flex-1">
          <Input id={`cc-${provider}`} className="h-9" inputMode="numeric" maxLength={5} value={code} onChange={(e) => setCode(e.target.value)} />
        </Field>
        <Button type="submit" size="sm" variant="outline" loading={save.isPending} disabled={code.replace(/\D/g, "") === (a.settings.country_code ?? "")}>
          Save
        </Button>
      </form>
      <p className="-mt-1.5 text-xs text-muted">{t("For example 91. Left empty, such numbers are skipped.")}</p>
      <p className={s?.status === "failed" ? "text-xs text-danger" : "text-xs text-muted"} role="status">
        {running
          ? t("Copying contacts…")
          : s?.status === "failed"
            ? t("The last copy stopped: {error}", { error: t(s.error ?? "unknown reason") })
            : s
              ? t("{in} brought in, {out} sent, {skipped} skipped, {failed} failed.", {
                  in: formatNumber(s.imported ?? 0), out: formatNumber(s.exported ?? 0), skipped: formatNumber(s.skipped ?? 0), failed: formatNumber(s.failed ?? 0),
                }) + (a.last_synced_at ? ` ${t("Last copied {time}.", { time: timeAgo(a.last_synced_at) })}` : "")
              : t("New and changed contacts are sent by themselves. Copy once to bring both lists together.")}
      </p>
      <div className="flex flex-wrap gap-2">
        <Button size="sm" variant="outline" loading={sync.isPending || running} onClick={() => sync.mutate(undefined)}>
          <RefreshCw /> Copy contacts now
        </Button>
        <FieldMappingButton provider={provider} name={provider === "salesforce" ? "Salesforce" : "Zoho CRM"} onReconnect={() => void signIn()} />
      </div>
    </>
  )
}

export function CrmCard({ provider }: { provider: "salesforce" | "zoho" }) {
  const name = provider === "salesforce" ? "Salesforce" : "Zoho CRM"
  return (
    <AccountCard
      provider={provider}
      name={name}
      letter={provider === "salesforce" ? "S" : "Z"}
      hue={provider === "salesforce" ? 200 : 4}
      description="Copy contacts in both directions. Names you changed here are never overwritten."
      disconnectNote="Contacts stop being copied. Those already here and there stay."
    >
      {(a) => <CrmControls key={a.settings.country_code ?? ""} a={a} provider={provider} />}
    </AccountCard>
  )
}
