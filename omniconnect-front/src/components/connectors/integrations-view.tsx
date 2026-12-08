"use client"

import { useState } from "react"
import Link from "next/link"
import { useQuery, type UseQueryResult } from "@tanstack/react-query"
import { ExternalLink, FileSpreadsheet, Plug, RefreshCw, Unplug } from "lucide-react"
import { toast } from "sonner"
import { StatusBadge } from "@/components/ui/badge"
import { Button, buttonClass } from "@/components/ui/button"
import { Field, Input } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { PageHeader } from "@/components/shared/page-header"
import { Stagger, StaggerItem } from "@/components/shared/motion"
import { confirm } from "@/components/shared/confirm"
import { ConnectorsNav } from "@/components/connectors/connectors-nav"
import { googleApi, hubspotApi } from "@/api/connectors.api"
import { paymentConnectionApi, shopifyApi } from "@/api/commerce.api"
import { useMutate } from "@/hooks/use-mutate"
import { errorMessage } from "@/lib/http"
import { formatDate } from "@/lib/utils"
import type { IntegrationStatus } from "@/types/models"

function Tile({ letter, hue }: { letter: string; hue: number }) {
  return (
    <span
      className="flex size-11 shrink-0 items-center justify-center rounded-xl font-display text-lg font-semibold text-white shadow-soft"
      style={{ background: `linear-gradient(135deg, hsl(${hue} 70% 52%), hsl(${(hue + 30) % 360} 70% 42%))` }}
      aria-hidden
    >
      {letter}
    </span>
  )
}

function IntegrationCard({
  name,
  description,
  letter,
  hue,
  status,
  children,
}: {
  name: string
  description: string
  letter: string
  hue: number
  status: UseQueryResult<IntegrationStatus>
  children: React.ReactNode
}) {
  const s = status.data
  return (
    <div className="flex h-full flex-col rounded-[var(--radius-lg)] border border-border bg-surface p-5 shadow-soft transition-shadow hover:shadow-lift">
      <div className="flex items-start gap-3">
        <Tile letter={letter} hue={hue} />
        <div className="min-w-0 flex-1">
          <div className="flex items-center justify-between gap-2">
            <h3 className="font-semibold">{name}</h3>
            {status.isLoading ? (
              <Skeleton className="h-5 w-20 rounded-full" />
            ) : (
              <StatusBadge status={status.error ? "error" : s?.connected ? "connected" : "disconnected"} />
            )}
          </div>
          <p className="mt-1 text-[13px] text-muted">{description}</p>
          {s?.connected && (s.account || s.email || s.shop) && (
            <p className="mt-2 truncate text-xs text-fg">
              {s.account ?? s.email ?? s.shop}
              {s.connected_at ? <span className="text-muted">, since {formatDate(s.connected_at)}</span> : null}
            </p>
          )}
        </div>
      </div>
      <div className="mt-5 flex flex-1 flex-col justify-end gap-3">{children}</div>
    </div>
  )
}

async function goToOAuth(fn: () => Promise<{ url: string }>) {
  try {
    const { url } = await fn()
    window.location.assign(url)
  } catch (e) {
    toast.error(errorMessage(e))
  }
}

function DisconnectButton({ name, onConfirm, loading }: { name: string; onConfirm: () => void; loading?: boolean }) {
  return (
    <Button
      variant="ghost"
      size="sm"
      loading={loading}
      onClick={async () => {
        if (await confirm({ title: `Disconnect ${name}?`, danger: true, confirmLabel: "Disconnect" })) onConfirm()
      }}
    >
      <Unplug /> Disconnect
    </Button>
  )
}

function HubSpotCard() {
  const status = useQuery({ queryKey: ["integrations", "hubspot"], queryFn: hubspotApi.status })
  const sync = useMutate(() => hubspotApi.sync(), {
    success: (d) => (d?.synced !== undefined ? `Synced ${d.synced} contacts` : "HubSpot sync started"),
  })
  const disconnect = useMutate(() => hubspotApi.disconnect(), { success: "HubSpot disconnected", invalidate: [["integrations", "hubspot"]] })
  return (
    <IntegrationCard
      name="HubSpot"
      letter="H"
      hue={18}
      status={status}
      description="Sync contacts both ways and trigger WhatsApp messages from HubSpot workflows."
    >
      <div className="flex flex-wrap gap-2">
        {status.data?.connected ? (
          <>
            <Button size="sm" variant="outline" loading={sync.isPending} onClick={() => sync.mutate()}>
              <RefreshCw /> Sync contacts now
            </Button>
            <DisconnectButton name="HubSpot" loading={disconnect.isPending} onConfirm={() => disconnect.mutate()} />
          </>
        ) : (
          <Button size="sm" onClick={() => goToOAuth(hubspotApi.connect)}>
            <Plug /> Connect HubSpot
          </Button>
        )}
      </div>
    </IntegrationCard>
  )
}

function GoogleSheetsCard() {
  const status = useQuery({ queryKey: ["integrations", "google"], queryFn: googleApi.status })
  const disconnect = useMutate(() => googleApi.disconnect(), { success: "Google disconnected", invalidate: [["integrations", "google"]] })
  const [sheetId, setSheetId] = useState("")
  const meta = useMutate((id: string) => googleApi.sheetMetadata({ spreadsheet_id: id }))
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
              const id = sheetId.trim().match(/\/d\/([^/]+)/)?.[1] ?? sheetId.trim()
              if (id) meta.mutate(id)
            }}
          >
            <Field label="Test a spreadsheet" className="flex-1">
              <Input value={sheetId} onChange={(e) => setSheetId(e.target.value)} placeholder="Spreadsheet URL or ID" className="h-9" />
            </Field>
            <Button type="submit" size="sm" variant="outline" loading={meta.isPending}>
              <FileSpreadsheet /> Check
            </Button>
          </form>
          {meta.data && (
            <div className="rounded-lg bg-surface-2/70 p-3 text-xs">
              <p className="font-medium text-fg">{meta.data.title}</p>
              <p className="text-muted">Sheets: {meta.data.sheets.map((s) => s.title).join(", ") || "none"}</p>
            </div>
          )}
          <div>
            <DisconnectButton name="Google" loading={disconnect.isPending} onConfirm={() => disconnect.mutate()} />
          </div>
        </>
      ) : (
        <div>
          <Button size="sm" onClick={() => goToOAuth(googleApi.connect)}>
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
  return (
    <IntegrationCard
      name="Shopify"
      letter="S"
      hue={95}
      status={status}
      description="Order updates, abandoned cart recovery and COD confirmation for your store."
    >
      <div>
        <Link href="/commerce/storefront" className={buttonClass(connected ? "outline" : "primary", "sm")}>
          {connected ? <ExternalLink /> : <Plug />} {connected ? "Manage store" : "Connect Shopify"}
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
  return (
    <IntegrationCard name={name} letter={letter} hue={hue} status={status} description={description}>
      <div>
        <Link href={`/commerce/payments?provider=${provider}`} className={buttonClass(connected ? "outline" : "primary", "sm")}>
          {connected ? <ExternalLink /> : <Plug />} {connected ? "Manage payments" : `Connect ${name}`}
        </Link>
      </div>
    </IntegrationCard>
  )
}

export function IntegrationsView() {
  return (
    <>
      <PageHeader title="Integrations" description="Connect the tools your team already uses." />
      <ConnectorsNav />
      <Stagger className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
        <StaggerItem>
          <HubSpotCard />
        </StaggerItem>
        <StaggerItem>
          <GoogleSheetsCard />
        </StaggerItem>
        <StaggerItem>
          <ShopifyCard />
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
