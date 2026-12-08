import type { Metadata } from "next"
import { InboxAnalyticsView } from "@/components/analytics/inbox-analytics-view"

export const metadata: Metadata = { title: "Inbox analytics" }

export default function Page() {
  return <InboxAnalyticsView />
}
