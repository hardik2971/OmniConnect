import type { Metadata } from "next"
import { CampaignsView } from "@/components/campaigns/campaigns-view"

export const metadata: Metadata = { title: "Scheduled campaigns" }

export default function Page() {
  return <CampaignsView scheduledOnly />
}
