import type { Metadata } from "next"
import { RulesView } from "@/components/automations/rules-view"

export const metadata: Metadata = { title: "Automations" }

export default function Page() {
  return <RulesView />
}
