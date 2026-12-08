"use client"

import { useRouter } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { ScrollText } from "lucide-react"
import { Badge } from "@/components/ui/badge"
import { Switch } from "@/components/ui/switch"
import { CrudSection } from "@/components/shared/crud-page"
import { PageHeader } from "@/components/shared/page-header"
import { ConnectorsNav, toOptions } from "@/components/connectors/connectors-nav"
import { connectorWebhooksApi } from "@/api/connectors.api"
import { useMutate } from "@/hooks/use-mutate"
import { formatDate } from "@/lib/utils"
import type { WebhookEndpoint } from "@/types/models"

export function WebhooksView() {
  const router = useRouter()
  const events = useQuery({ queryKey: ["webhooks", "events"], queryFn: connectorWebhooksApi.events })
  const numbers = useQuery({ queryKey: ["webhooks", "numbers"], queryFn: connectorWebhooksApi.numbers })
  const toggle = useMutate((w: WebhookEndpoint) => connectorWebhooksApi.update(w.id, { is_active: !w.is_active }), {
    success: "Webhook updated",
    invalidate: [["webhooks", "list"]],
  })

  return (
    <>
      <PageHeader title="Webhooks" description="Push WhatsApp events to your own server the moment they happen." />
      <ConnectorsNav />
      <CrudSection<WebhookEndpoint>
        queryKey={["webhooks", "list"]}
        api={connectorWebhooksApi}
        entity="Webhook"
        formSize="lg"
        empty={{ title: "No webhooks yet", description: "Add an endpoint to receive messages, status updates and more." }}
        toForm={(w) => ({ ...w })}
        fields={[
          { name: "name", label: "Name", placeholder: "Order system", full: true },
          { name: "url", label: "Endpoint URL", type: "url", required: true, placeholder: "https://example.com/webhooks/omniconnect", full: true },
          { name: "events", label: "Events", type: "multiselect", required: true, options: toOptions(events.data) },
          {
            name: "phone_number_ids",
            label: "Phone numbers",
            type: "multiselect",
            hint: "Leave empty to receive events for every number.",
            options: (numbers.data ?? []).map((n) => ({ value: n.id, label: n.display_phone_number })),
          },
          { name: "secret", label: "Signing secret", type: "password", hint: "Used to sign each delivery so you can verify it came from OmniConnect.", full: true },
          { name: "is_active", label: "Active", type: "switch", defaultValue: true },
        ]}
        rowActions={(w) => [{ label: "View deliveries", icon: <ScrollText />, onSelect: () => router.push(`/connectors/webhooks/logs?webhook_id=${w.id}`) }]}
        columns={[
          {
            key: "url",
            header: "Endpoint",
            cell: (w) => (
              <div className="min-w-0">
                <p className="font-medium">{w.name || "Webhook"}</p>
                <p className="max-w-xs truncate font-mono text-xs text-muted">{w.url}</p>
              </div>
            ),
          },
          {
            key: "events",
            header: "Events",
            cell: (w) => (
              <div className="flex max-w-xs flex-wrap gap-1">
                {w.events.slice(0, 3).map((e) => <Badge key={e} tone="accent">{e}</Badge>)}
                {w.events.length > 3 && <Badge>+{w.events.length - 3}</Badge>}
              </div>
            ),
          },
          { key: "created", header: "Added", hideOnMobile: true, cell: (w) => <span className="text-muted">{formatDate(w.created_at)}</span> },
          {
            key: "active",
            header: "Active",
            cell: (w) => (
              <div onClick={(e) => e.stopPropagation()}>
                <Switch label={`${w.is_active ? "Pause" : "Activate"} webhook`} checked={w.is_active} onCheckedChange={() => toggle.mutate(w)} />
              </div>
            ),
          },
        ]}
      />
    </>
  )
}
