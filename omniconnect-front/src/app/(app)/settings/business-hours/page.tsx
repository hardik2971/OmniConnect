import type { Metadata } from "next"
import { BusinessHoursView } from "@/components/settings/business-hours-view"

export const metadata: Metadata = { title: "Business hours" }

export default function Page() {
  return <BusinessHoursView />
}
