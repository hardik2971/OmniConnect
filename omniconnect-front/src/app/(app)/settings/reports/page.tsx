import type { Metadata } from "next"
import { ReportsView } from "@/components/settings/reports-view"

export const metadata: Metadata = { title: "Scheduled reports" }

export default function Page() {
  return <ReportsView />
}
