import type { Metadata } from "next"
import { SwitchPlanView } from "@/components/billing/switch-plan-view"

export const metadata: Metadata = { title: "Switch plan" }

export default function Page() {
  return <SwitchPlanView />
}
