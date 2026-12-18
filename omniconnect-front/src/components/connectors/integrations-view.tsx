"use client"

import { useEffect, useState } from "react"
import Link from "next/link"
import { useQuery } from "@tanstack/react-query"
import { ExternalLink, FileSpreadsheet, Plug, RefreshCw, Unplug } from "lucide-react"
import { toast } from "sonner"
import { Button, buttonClass } from "@/components/ui/button"
import { Field, Input, Select } from "@/components/ui/input"
import { PageHeader } from "@/components/shared/page-header"
import { Stagger, StaggerItem } from "@/components/shared/motion"
import { confirm } from "@/components/shared/confirm"
import { CrmCard, GoogleCalendarCard } from "@/components/connectors/account-cards"
import { FieldMappingButton } from "@/components/connectors/field-mapping-dialog"
import { IntegrationCard } from "@/components/connectors/integration-card"
import { ConnectorsNav } from "@/components/connectors/connectors-nav"
import { googleApi, hubspotApi } from "@/api/connectors.api"
import { paymentConnectionApi, shopifyApi, wooApi } from "@/api/commerce.api"
import { useMutate } from "@/hooks/use-mutate"
import { errorMessage } from "@/lib/http"
import { T, translate, useT } from "@/lib/i18n"
import { canAccess } from "@/lib/rbac"
import { useAuthStore } from "@/store/auth-store"

async function goToOAuth(fn: () => Promise<{ url: string }>) {
  try {
    const { url } = await fn()
    window.location.assign(url)
  } catch (e) {
    toast.error(translate(errorMessage(e)))
  }
}

function DisconnectButton({ name, onConfirm, loading }: { name: string; onConfirm: () => void; loading?: boolean }) {
  const t = useT()
  return (
    <Button
      variant="ghost"
      size="sm"
      loading={loading}
      onClick={async () => {
        if (await confirm({ title: t("Disconnect {name}?", { name }), danger: true, confirmLabel: "Disconnect" })) onConfirm()
      }}
    >
      <Unplug /> Disconnect
    </Button>
  )
}

function HubSpotCard() {
  const status = useQuery({ queryKey: ["integrations", "hubspot"], queryFn: hubspotApi.status })
  // The OAuth callback redirects back with ?hubspot=connected|error.
  useEffect(() => {
    const url = new URL(window.location.href)
    const result = url.searchParams.get("hubspot")
    if (!result) return
    if (result === "connected") toast.success(translate("HubSpot connected"))
    else toast.error(translate("HubSpot connection failed. Try again."))
    url.searchParams.delete("hubspot")
    window.history.replaceState(null, "", url.pathname + url.search)
  }, [])
  const sync = useMutate(() => hubspotApi.sync(), {
    success: (d) => {
      const imp = d?.imported
      const exp = d?.exported
      if (!imp || !exp) return "HubSpot sync complete"
      const failed = imp.failed + exp.failed
      const counts = { imported: imp.created + imp.updated + imp.linked, exported: exp.created + exp.updated + exp.linked, failed }
      return failed
        ? translate("HubSpot sync complete: {imported} contacts imported, {exported} exported, {failed} failed", counts)
        : translate("HubSpot sync complete: {imported} contacts imported, {exported} exported", counts)
    },
    invalidate: [["contacts"]],
  })
  const disconnect = useMutate(() => hubspotApi.disconnect(), { success: "HubSpot disconnected", invalidate: [["integrations", "hubspot"]] })
  const s = status.data
  const t = useT()
  return (
    <IntegrationCard
      name="HubSpot"
      letter="H"
      hue={18}
      status={status}
      description="Sync contacts both ways and trigger WhatsApp messages from HubSpot workflows."
    >
      {s?.connected && s.hub_domain && (
        <p className="truncate text-xs text-muted">
          {t("Portal {domain}", { domain: s.hub_domain })}
          {s.hub_id ? ` (${t("ID {id}", { id: s.hub_id })})` : ""}
        </p>
      )}
      {!s?.connected && s?.configured === false && (
        <p className="text-xs text-muted"><T>HubSpot isn&apos;t enabled on this OmniConnect server yet. Contact support to turn it on.</T></p>
      )}
      <div className="flex flex-wrap gap-2">
        {s?.connected ? (
          <>
            <Button size="sm" variant="outline" loading={sync.isPending} onClick={() => sync.mutate()}>
              <RefreshCw /> Sync contacts now
            </Button>
            <FieldMappingButton provider="hubspot" name="HubSpot" onReconnect={() => goToOAuth(hubspotApi.connect)} />
            <DisconnectButton name="HubSpot" loading={disconnect.isPending} onConfirm={() => disconnect.mutate()} />
          </>
        ) : (
          <Button size="sm" disabled={s?.configured === false} onClick={() => goToOAuth(hubspotApi.connect)}>
            <Plug /> Connect HubSpot
          </Button>
        )}
      </div>
    </IntegrationCard>
  )
}

/** A1 range for the first rows of a tab; the tab name is quoted so spaces and punctuation work. */
function previewRange(tab: string) {
  return `'${tab.replace(/'/g, "''")}'!A1:Z10`
}

function GoogleSheetsCard() {
  const status = useQuery({ queryKey: ["integrations", "google"], queryFn: googleApi.status })
  // The OAuth callback redirects back with ?google=connected|error.
  useEffect(() => {
    const url = new URL(window.location.href)
    const result = url.searchParams.get("google")
    if (!result) return
    if (result === "connected") toast.success(translate("Google connected"))
    else toast.error(translate("Google connection failed. Try again."))
    url.searchParams.delete("google")
    window.history.replaceState(null, "", url.pathname + url.search)
  }, [])
  const disconnect = useMutate(() => googleApi.disconnect(), { success: "Google disconnected", invalidate: [["integrations", "google"]] })
  const [spreadsheet, setSpreadsheet] = useState("")
  const [tab, setTab] = useState("")
  const meta = useMutate((value: string) => googleApi.sheetMetadata({ spreadsheet: value }), {
    onSuccess: (data) => setTab(data.tabs.find((t) => t.title)?.title ?? ""),
  })
  const preview = useMutate((v: { spreadsheet: string; tab: string }) => googleApi.readSheet({ spreadsheet: v.spreadsheet, range: previewRange(v.tab) }))
  const tabs = (meta.data?.tabs ?? []).filter((x): x is typeof x & { title: string } => !!x.title)
  const rows = preview.data?.values ?? []
  const width = rows.reduce((n, r) => Math.max(n, r.length), 0)
  const t = useT()
  return (
    <IntegrationCard
      name="Google Sheets"
      letter="G"
      hue={140}
      status={status}
      description="Append chat leads and orders to a spreadsheet, or read rows inside chatbots."
    >
      {status.data?.connected ? (
        <>
          <form
            className="flex items-end gap-2"
            onSubmit={(e) => {
              e.preventDefault()
              const value = spreadsheet.trim()
              if (!value) return
              preview.reset()
              meta.mutate(value)
            }}
          >
            <Field label="Test a spreadsheet" className="flex-1">
              <Input value={spreadsheet} onChange={(e) => setSpreadsheet(e.target.value)} placeholder="Spreadsheet URL or ID" className="h-9" />
            </Field>
            <Button type="submit" size="sm" variant="outline" loading={meta.isPending}>
              <FileSpreadsheet /> Check
            </Button>
          </form>
          {meta.data && (
            <div className="space-y-3 rounded-lg bg-surface-2/70 p-3 text-xs">
              <p className="font-medium text-fg">{meta.data.title ?? t("Untitled spreadsheet")}</p>
              {tabs.length === 0 ? (
                <p className="text-muted"><T>This spreadsheet has no sheets.</T></p>
              ) : (
                <div className="flex items-end gap-2">
                  <Field label="Sheet" className="flex-1">
                    <Select
                      value={tab}
                      onChange={(e) => {
                        setTab(e.target.value)
                        preview.reset()
                      }}
                      className="h-9"
                    >
                      {tabs.map((x) => (
                        <option key={x.sheet_id ?? x.title} value={x.title}>
                          {x.title}
                        </option>
                      ))}
                    </Select>
                  </Field>
                  <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    disabled={!tab}
                    loading={preview.isPending}
                    onClick={() => preview.mutate({ spreadsheet: meta.data!.spreadsheet_id, tab })}
                  >
                    Preview
                  </Button>
                </div>
              )}
              {preview.data &&
                (rows.length === 0 ? (
                  <p className="text-muted"><T>This sheet is empty.</T></p>
                ) : (
                  <div className="max-h-56 overflow-auto rounded-md border border-border bg-surface">
                    <table className="w-full text-left">
                      <tbody>
                        {rows.map((row, i) => (
                          <tr key={i} className={i === 0 ? "font-medium text-fg" : "text-muted"}>
                            {Array.from({ length: width }, (_, j) => (
                              <td key={j} className="whitespace-nowrap border-b border-border px-2 py-1">
                                {String(row[j] ?? "")}
                              </td>
                            ))}
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                ))}
            </div>
          )}
          <div>
            <DisconnectButton name="Google" loading={disconnect.isPending} onConfirm={() => disconnect.mutate()} />
          </div>
        </>
      ) : (
        <div>
          <Button size="sm" disabled={status.data?.configured === false} onClick={() => goToOAuth(googleApi.connect)}>
            <Plug /> Connect Google
          </Button>
        </div>
      )}
    </IntegrationCard>
  )
}

function ShopifyCard() {
  const status = useQuery({ queryKey: ["shopify", "status"], queryFn: shopifyApi.status })
  const connected = !!status.data?.connected
  const t = useT()
  return (
    <IntegrationCard
      name="Shopify"
      letter="S"
      hue={95}
      status={status}
      description="Order updates, abandoned cart recovery and COD confirmation for your store."
    >
      <div>
        <Link href="/commerce/shopify" className={buttonClass(connected ? "outline" : "primary", "sm")}>
          {connected ? <ExternalLink /> : <Plug />} {connected ? <T>Manage store</T> : t("Connect {name}", { name: "Shopify" })}
        </Link>
      </div>
    </IntegrationCard>
  )
}

function WooCommerceCard() {
  const status = useQuery({ queryKey: ["woocommerce", "status"], queryFn: wooApi.status })
  const connected = !!status.data?.connected
  const t = useT()
  return (
    <IntegrationCard name="WooCommerce" letter="W" hue={275} status={status} description="Products, orders and discount codes from your WordPress store.">
      <div>
        <Link href="/commerce/woocommerce" className={buttonClass(connected ? "outline" : "primary", "sm")}>
          {connected ? <ExternalLink /> : <Plug />} {connected ? <T>Manage store</T> : t("Connect {name}", { name: "WooCommerce" })}
        </Link>
      </div>
    </IntegrationCard>
  )
}

function PaymentCard({
  provider,
  name,
  letter,
  hue,
  description,
}: {
  provider: "razorpay" | "creem"
  name: string
  letter: string
  hue: number
  description: string
}) {
  const status = useQuery({ queryKey: ["payment-connection", provider], queryFn: paymentConnectionApi(provider).status })
  const connected = !!status.data?.connected
  const t = useT()
  return (
    <IntegrationCard name={name} letter={letter} hue={hue} status={status} description={description}>
      <div>
        <Link href={`/commerce/payments?provider=${provider}`} className={buttonClass(connected ? "outline" : "primary", "sm")}>
          {connected ? <ExternalLink /> : <Plug />} {connected ? t("Manage payments") : t("Connect {name}", { name })}
        </Link>
      </div>
    </IntegrationCard>
  )
}

export function IntegrationsView() {
  const isAdmin = canAccess(useAuthStore((s) => s.roles), "settings") // only they may sign in to these accounts
  return (
    <>
      <PageHeader title="Integrations" description="Connect the tools your team already uses." />
      <ConnectorsNav />
      <Stagger className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
        {isAdmin && (
          <>
            <StaggerItem>
              <HubSpotCard />
            </StaggerItem>
            <StaggerItem>
              <GoogleSheetsCard />
            </StaggerItem>
            <StaggerItem>
              <GoogleCalendarCard />
            </StaggerItem>
            <StaggerItem>
              <CrmCard provider="salesforce" />
            </StaggerItem>
            <StaggerItem>
              <CrmCard provider="zoho" />
            </StaggerItem>
          </>
        )}
        <StaggerItem>
          <ShopifyCard />
        </StaggerItem>
        <StaggerItem>
          <WooCommerceCard />
        </StaggerItem>
        <StaggerItem>
          <PaymentCard provider="razorpay" name="Razorpay" letter="R" hue={220} description="Send payment links and QR codes in chats and track every payment." />
        </StaggerItem>
        <StaggerItem>
          <PaymentCard provider="creem" name="Creem" letter="C" hue={265} description="Collect international card payments with links sent on WhatsApp." />
        </StaggerItem>
      </Stagger>
    </>
  )
}
