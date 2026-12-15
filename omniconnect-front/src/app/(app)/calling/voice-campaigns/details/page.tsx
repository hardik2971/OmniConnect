import type { Metadata } from "next"
import { Suspense } from "react"
import { VoiceCampaignView } from "@/components/calling/voice-campaign-view"

export const metadata: Metadata = { title: "Voice campaign" }

export default function Page() {
  return (
    <Suspense>
      <VoiceCampaignView />
    </Suspense>
  )
}
