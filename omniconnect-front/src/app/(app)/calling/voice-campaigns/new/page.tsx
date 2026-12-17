import type { Metadata } from "next"
import { Suspense } from "react"
import { NewVoiceCampaignView } from "@/components/calling/new-voice-campaign-view"

export const metadata: Metadata = { title: "New voice campaign" }

export default function Page() {
  return (
    <Suspense>
      <NewVoiceCampaignView />
    </Suspense>
  )
}
