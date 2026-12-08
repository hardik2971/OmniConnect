import { Suspense } from "react"
import type { Metadata } from "next"
import { CampaignDetailsView } from "@/components/campaigns/campaign-details-view"

export const metadata: Metadata = { title: "Campaign report" }

export default function Page() {
  return (
    <Suspense>
      <CampaignDetailsView />
    </Suspense>
  )
}
