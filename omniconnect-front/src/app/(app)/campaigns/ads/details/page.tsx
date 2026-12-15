import type { Metadata } from "next"
import { Suspense } from "react"
import { AdCampaignView } from "@/components/ads/ad-campaign-view"

export const metadata: Metadata = { title: "Ad campaign" }

export default function Page() {
  return (
    <Suspense>
      <AdCampaignView />
    </Suspense>
  )
}
