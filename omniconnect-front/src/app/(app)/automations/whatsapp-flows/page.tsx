import type { Metadata } from "next"
import { WhatsAppFlowsView } from "@/components/automations/whatsapp-flows-view"

export const metadata: Metadata = { title: "WhatsApp Flows" }

export default function Page() {
  return <WhatsAppFlowsView />
}
