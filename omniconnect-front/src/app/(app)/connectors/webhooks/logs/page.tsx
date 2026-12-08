import { Suspense } from "react"
import type { Metadata } from "next"
import { WebhookLogsView } from "@/components/connectors/webhook-logs-view"

export const metadata: Metadata = { title: "Webhook logs" }

export default function Page() {
  return (
    <Suspense>
      <WebhookLogsView />
    </Suspense>
  )
}
