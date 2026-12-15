import type { Metadata } from "next"
import { PhoneCallsView } from "@/components/calling/phone-calls-view"

export const metadata: Metadata = { title: "Phone calls" }

export default function Page() {
  return <PhoneCallsView />
}
