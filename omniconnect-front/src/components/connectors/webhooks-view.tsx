"use client"

import { useState } from "react"
import { useRouter } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { KeyRound, Phone, RefreshCw, ScrollText, Send } from "lucide-react"
import { Badge, type Tone } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Switch } from "@/components/ui/switch"
import { CopyButton } from "@/components/shared/copy-button"
import { CrudSection } from "@/components/shared/crud-page"
import { PageHeader } from "@/components/shared/page-header"
import { confirm } from "@/components/shared/confirm"
import { ConnectorsNav, StatusCode, toOptions } from "@/components/connectors/connectors-nav"
import { connectorWebhooksApi, type WebhookBody, type WebhookLog } from "@/api/connectors.api"
import { useMutate } from "@/hooks/use-mutate"
import { T, useT } from "@/lib/i18n"
import { formatDate, timeAgo } from "@/lib/utils"
import type { WebhookEndpoint } from "@/types/models"

type Values = Record<string, unknown>

const HEALTH: Record<NonNullable<WebhookEndpoint["health"]>, { label: string; tone: Tone }> = {
  healthy: { label: "Healthy", tone: "success" },
  degraded: { label: "Unreliable", tone: "warning" },
  failing: { label: "Failing", tone: "danger" },
}

/** Form values → POST/PATCH body. An empty secret is left out (create: the API generates one; edit: unchanged). */
function toBody(v: Values): WebhookBody {
  const body: WebhookBody = {
    name: typeof v.name === "string" && v.name.trim() ? v.name.trim() : null,
    url: String(v.url ?? "").trim(),
    status: v.is_active ? "enabled" : "disabled",
    event_types: (v.event_types as string[]) ?? [],
  }
  if (typeof v.secret === "string" && v.secret.trim()) body.secret = v.secret.trim()
  return body
}

function SecretDialog({ hook, onClose }: { hook: WebhookEndpoint | null; onClose: () => void }) {
  const [secret, setSecret] = useState<string | null>(null)
  const regenerate = useMutate(() => connectorWebhooksApi.update(hook!.id, { regenerate_secret: true }), {
    success: "New signing secret generated",
    invalidate: [["webhooks", "list"]],
    onSuccess: (w) => setSecret(w.secret ?? null),
  })
  const value = secret ?? hook?.secret ?? ""
  return (
    <Dialog
      open={!!hook}
      onClose={() => {
        setSecret(null)
        onClose()
      }}
      title="Signing secret"
      description={hook ? hook.name || hook.url : undefined}
      footer={
        <Button
          variant="outline"
          loading={regenerate.isPending}
          onClick={async () => {
            if (await confirm({ title: "Generate a new secret?", description: "Deliveries are signed with the new secret immediately. Update your server first.", danger: true, confirmLabel: "Regenerate" }))
              regenerate.mutate()
          }}
        >
          <RefreshCw /> Regenerate
        </Button>
      }
    >
      <div className="space-y-3 text-sm">
        <div className="break-all rounded-xl border border-border bg-surface-2 p-3 font-mono text-sm">{value}</div>
        {value && <CopyButton value={value} label="Copy secret" />}
        <p className="text-xs text-muted">
          <T>Every delivery carries</T> <code className="font-mono">{hook?.signature_header ?? "X-OmniConnect-Signature"}: sha256=&lt;hex&gt;</code>, <T>the HMAC-SHA256 of</T>{" "}
          <code className="font-mono">&lt;X-OmniConnect-Timestamp&gt;.&lt;raw body&gt;</code> <T>keyed with this secret.</T>
        </p>
      </div>
    </Dialog>
  )
}

function TestResultDialog({ result, onClose }: { result: (WebhookLog & { success: boolean }) | null; onClose: () => void }) {
  const t = useT()
  return (
    <Dialog open={!!result} onClose={onClose} title={result?.success ? "Test delivered" : "Test delivery failed"} description={result?.url} size="lg">
      {result && (
        <div className="space-y-3 text-sm">
          <div className="flex items-center gap-2">
            <StatusCode code={result.status_code} />
            <span className="text-xs text-muted">{result.status_code ? `HTTP ${result.status_code}` : t("No response (network error or timeout)")}</span>
          </div>
          <p className="text-[13px] font-medium"><T>Response</T></p>
          <pre className="scrollbar-thin max-h-60 overflow-auto rounded-xl bg-surface-2 p-3 font-mono text-xs whitespace-pre-wrap">{result.response_body || t("Empty response body.")}</pre>
        </div>
      )}
    </Dialog>
  )
}

export function WebhooksView() {
  const router = useRouter()
  const t = useT()
  const events = useQuery({ queryKey: ["webhooks", "events"], queryFn: connectorWebhooksApi.events })
  const numbers = useQuery({ queryKey: ["webhooks", "numbers"], queryFn: connectorWebhooksApi.numbers })
  const [secretFor, setSecretFor] = useState<WebhookEndpoint | null>(null)
  const [testResult, setTestResult] = useState<(WebhookLog & { success: boolean }) | null>(null)
  const toggle = useMutate((w: WebhookEndpoint) => connectorWebhooksApi.update(w.id, { status: w.status === "enabled" ? "disabled" : "enabled" }), {
    success: "Webhook updated",
    invalidate: [["webhooks", "list"]],
  })
  const test = useMutate((id: string) => connectorWebhooksApi.test(id), {
    invalidate: [["webhooks", "logs"]],
    onSuccess: (r) => setTestResult(r),
  })
  const number = numbers.data?.[0]
  const eventLabel = (v: string) => toOptions(events.data).find((o) => o.value === v)?.label ?? v

  return (
    <>
      <PageHeader title="Webhooks" description="Push WhatsApp events to your own server the moment they happen." />
      <ConnectorsNav />
      {number && (
        <p className="mb-4 flex items-center gap-2 text-[13px] text-muted">
          <Phone className="size-3.5" /> {t("Webhooks receive events for {name}", { name: number.display_name })}
          {number.phone_number ? <span className="font-mono">+{number.phone_number.replace(/^\+/, "")}</span> : null}.
        </p>
      )}
      <CrudSection<WebhookEndpoint>
        queryKey={["webhooks", "list"]}
        api={connectorWebhooksApi}
        entity="Webhook"
        formSize="lg"
        empty={{ title: "No webhooks yet", description: "Add an endpoint to receive messages, status updates and more." }}
        toForm={(w) => ({ name: w.name ?? "", url: w.url, event_types: w.event_types ?? [], is_active: w.status === "enabled", secret: "" })}
        toBody={(v) => toBody(v) as unknown as Values}
        fields={[
          { name: "name", label: "Name", placeholder: "Order system", full: true, max: 255 },
          { name: "url", label: "Endpoint URL", type: "url", required: true, placeholder: "https://example.com/webhooks/omniconnect", full: true },
          { name: "event_types", label: "Events", type: "multiselect", required: true, options: toOptions(events.data) },
          {
            name: "secret",
            label: "Signing secret (optional)",
            type: "password",
            placeholder: "Leave empty to keep or auto-generate",
            hint: "At least 16 characters. Leave empty and we generate one (or keep the current one when editing).",
            full: true,
            max: 255,
          },
          { name: "is_active", label: "Active", type: "switch", defaultValue: true },
        ]}
        rowActions={(w) => [
          { label: "Send test delivery", icon: <Send />, onSelect: () => test.mutate(w.id), disabled: test.isPending },
          { label: "Signing secret", icon: <KeyRound />, onSelect: () => setSecretFor(w) },
          { label: "View deliveries", icon: <ScrollText />, onSelect: () => router.push(`/connectors/webhooks/logs?webhook_id=${w.id}`) },
        ]}
        columns={[
          {
            key: "url",
            header: "Endpoint",
            cell: (w) => (
              <div className="min-w-0">
                <p className="font-medium">{w.name || t("Webhook")}</p>
                <p className="max-w-xs truncate font-mono text-xs text-muted">{w.url}</p>
              </div>
            ),
          },
          {
            key: "events",
            header: "Events",
            cell: (w) => {
              const list = w.event_types ?? []
              return (
                <div className="flex max-w-xs flex-wrap gap-1">
                  {list.slice(0, 3).map((e) => (
                    <Badge key={e} tone="accent">
                      {eventLabel(e)}
                    </Badge>
                  ))}
                  {list.length > 3 && <Badge>+{list.length - 3}</Badge>}
                </div>
              )
            },
          },
          {
            key: "health",
            header: "Health",
            hideOnMobile: true,
            cell: (w) => (
              <span>
                {w.health ? <Badge tone={HEALTH[w.health].tone}>{t(HEALTH[w.health].label)}</Badge> : <span className="text-muted"><T>No deliveries yet</T></span>}
                {w.last_dispatched_at && <span className="mt-0.5 block text-xs text-muted">{timeAgo(w.last_dispatched_at)}</span>}
              </span>
            ),
          },
          { key: "created", header: "Added", hideOnMobile: true, cell: (w) => <span className="text-muted">{formatDate(w.created_at)}</span> },
          {
            key: "active",
            header: "Active",
            cell: (w) => (
              <div onClick={(e) => e.stopPropagation()}>
                <Switch label={t(w.status === "enabled" ? "Pause webhook" : "Activate webhook")} checked={w.status === "enabled"} onCheckedChange={() => toggle.mutate(w)} />
              </div>
            ),
          },
        ]}
      />
      <SecretDialog hook={secretFor} onClose={() => setSecretFor(null)} />
      <TestResultDialog result={testResult} onClose={() => setTestResult(null)} />
    </>
  )
}
