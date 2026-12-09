import { Suspense } from "react"
import type { Metadata } from "next"
import { CampaignWizard } from "@/components/campaigns/campaign-wizard"

export const metadata: Metadata = { title: "New campaign" }

export default function Page() {
  return (
    <Suspense>
      <CampaignWizard />
    </Suspense>
  )
}
