import type { Metadata } from "next"
import { ApiLogsView } from "@/components/connectors/api-logs-view"

export const metadata: Metadata = { title: "API logs" }

export default function Page() {
  return <ApiLogsView />
}
