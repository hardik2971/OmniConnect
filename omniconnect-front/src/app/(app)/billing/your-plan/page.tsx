import type { Metadata } from "next"
import { YourPlanView } from "@/components/billing/your-plan-view"

export const metadata: Metadata = { title: "Your plan" }

export default function Page() {
  return <YourPlanView />
}
