import type { Metadata } from "next"
import { VoiceCampaignsView } from "@/components/calling/voice-campaigns-view"

export const metadata: Metadata = { title: "Voice campaigns" }

export default function Page() {
  return <VoiceCampaignsView />
}
