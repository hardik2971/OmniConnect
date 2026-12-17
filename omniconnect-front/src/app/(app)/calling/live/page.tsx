import type { Metadata } from "next"
import { LiveCallsView } from "@/components/calling/live-calls-view"

export const metadata: Metadata = { title: "Live calls" }

export default function Page() {
  return <LiveCallsView />
}
