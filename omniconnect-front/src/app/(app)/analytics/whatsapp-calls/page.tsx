import type { Metadata } from "next"
import { CallsAnalyticsView } from "@/components/analytics/calls-analytics-view"

export const metadata: Metadata = { title: "WhatsApp call analytics" }

export default function Page() {
  return <CallsAnalyticsView />
}
